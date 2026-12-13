<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Services\Payments\DTOs\PaymentVerificationResult;
use App\Services\Payments\Mpesa\MpesaCallbackVerificationService;
use App\Services\Payments\Mpesa\MpesaProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MpesaCallbackVerificationServiceTest extends TestCase
{
    use DatabaseMigrations;

    private const CHECKOUT_REFERENCE = 'ws_CO_test123456';

    private const MERCHANT_REFERENCE = 'merchant-test-123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.shortcode' => '174379',
        ]);

        Http::preventStrayRequests();
    }

    /**
     * Create an unresolved payment with STK Push evidence.
     */
    private function createFixture(): array
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => 400000,
            'currency' => 'KES',
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => 1,
                'provider' => PaymentProvider::Mpesa,
                'provider_reference' => self::CHECKOUT_REFERENCE,
                'amount_minor' => 400000,
                'status' => PaymentAttemptStatus::Processing,
                'started_at' => now()->subMinute(),
                'completed_at' => null,
                'request_payload' => [
                    'environment' => 'sandbox',
                    'BusinessShortCode' => '174379',
                    'PartyB' => '174379',
                    'TransactionType' => 'CustomerPayBillOnline',
                    'Amount' => 4000,
                    'AccountReference' => 'A1',
                    'phone_last_four' => '5678',
                ],
                'response_payload' => [
                    'MerchantRequestID' => self::MERCHANT_REFERENCE,
                    'CheckoutRequestID' => self::CHECKOUT_REFERENCE,
                    'ResponseCode' => '0',
                ],
            ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => self::CHECKOUT_REFERENCE,
            'event_type' => 'mpesa.stk.unverified',
            'payload' => [
                'merchant_request_id' => self::MERCHANT_REFERENCE,
                'checkout_request_id' => self::CHECKOUT_REFERENCE,
                'result_code' => '0',
                'amount_minor' => 400000,
                'receipt_number' => 'TEST123ABC',
                'transaction_date' => '20261212103000',
                'phone_last_four' => '5678',
            ],
            'headers' => null,
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        return [$order, $payment, $attempt, $callback];
    }

    private function verificationResult(
        PaymentVerificationStatus $status = PaymentVerificationStatus::Paid,
        ?string $resultCode = '0',
        string $reference = self::CHECKOUT_REFERENCE
    ): PaymentVerificationResult {
        return new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $reference,
            status: $status,
            queriedAt: CarbonImmutable::now('UTC'),
            resultCode: $resultCode,
            payload: [
                'CheckoutRequestID' => $reference,
                'ResponseCode' => '0',
                'ResultCode' => $resultCode,
            ]
        );
    }

    public function test_correlates_and_verifies_without_capturing_payment(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturnUsing(function () use (
                $callback,
                $payment,
                $attempt
            ): PaymentVerificationResult {
                // The provider request must happen outside
                // any database transaction.
                $this->assertSame(
                    0,
                    DB::transactionLevel()
                );

                // The callback association must already exist.
                $this->assertSame(
                    $payment->id,
                    $callback->fresh()->payment_id
                );

                $this->assertSame(
                    $attempt->id,
                    $callback->fresh()->payment_attempt_id
                );

                return $this->verificationResult();
            });

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $callback->refresh();

        $this->assertSame(
            $payment->id,
            $callback->payment_id
        );

        $this->assertSame(
            $attempt->id,
            $callback->payment_attempt_id
        );

        $this->assertSame(
            'paid',
            $callback->payload['stk_query_observation']['status']
        );

        $this->assertSame(
            '0',
            $callback->payload['stk_query_observation']['result_code']
        );

        $this->assertSame(
            self::CHECKOUT_REFERENCE,
            $callback->payload['stk_query_observation']['provider_reference']
        );

        $this->assertFalse($callback->processed);

        $this->assertNull($callback->processed_at);

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->fresh()->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertNull($payment->fresh()->paid_at);

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );
    }

    public function test_early_callback_can_be_correlated_later(): void
    {
        [, $payment, $attempt, $callback] =
            $this->createFixture();

        $response = $attempt->response_payload;

        // Simulate a callback arriving before the
        // STK Push response has been saved.
        $attempt->update([
            'provider_reference' => null,
            'response_payload' => null,
        ]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn($this->verificationResult());

        $service = app(MpesaCallbackVerificationService::class);

        $service->verify($callback);

        $this->assertNull(
            $callback->fresh()->payment_id
        );

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        // Simulate the provider acceptance being saved later.
        $attempt->update([
            'provider_reference' => self::CHECKOUT_REFERENCE,
            'response_payload' => $response,
        ]);

        $service->verify($callback);

        $this->assertSame(
            $payment->id,
            $callback->fresh()->payment_id
        );

        $this->assertSame(
            $attempt->id,
            $callback->fresh()->payment_attempt_id
        );

        $this->assertSame(
            'paid',
            $callback->fresh()->payload['stk_query_observation']['status']
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );
    }

    public function test_rejects_mismatched_merchant_reference(): void
    {
        [, , , $callback] = $this->createFixture();

        $payload = $callback->payload;

        $payload['merchant_request_id'] = 'different-merchant-request';

        $callback->update([
            'payload' => $payload,
        ]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldNotReceive('verifyPayment');

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertNull(
            $callback->fresh()->payment_id
        );

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );
    }

    public function test_rejects_changed_merchant_configuration(): void
    {
        [, , , $callback] = $this->createFixture();

        config([
            'services.mpesa.shortcode' => '600123',
        ]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldNotReceive('verifyPayment');

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertNull(
            $callback->fresh()->payment_id
        );

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );
    }

    public function test_inconclusive_query_remains_unresolved(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn(
                $this->verificationResult(
                    PaymentVerificationStatus::Unknown,
                    '1032'
                )
            );

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertSame(
            'unknown',
            $callback->fresh()->payload['stk_query_observation']['status']
        );

        $this->assertSame(
            '1032',
            $callback->fresh()->payload['stk_query_observation']['result_code']
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->fresh()->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );
    }

    public function test_discards_query_result_when_attempt_changes(): void
    {
        [, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturnUsing(function () use (
                $attempt
            ): PaymentVerificationResult {
                // Simulate a record change while the
                // external verification request is running.
                $response = $attempt->response_payload;

                $response['MerchantRequestID'] = 'changed-merchant';

                $attempt->update([
                    'response_payload' => $response,
                ]);

                return $this->verificationResult();
            });

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );
    }

    public function test_rejects_mismatched_query_response_reference(): void
    {
        [, , , $callback] = $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn(
                $this->verificationResult(
                    reference: 'different-checkout-reference'
                )
            );

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );
    }

    public function test_provider_failure_preserves_correlated_callback(): void
    {
        [, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andThrow(
                new RuntimeException(
                    'M-Pesa payment verification request failed.'
                )
            );

        try {
            app(MpesaCallbackVerificationService::class)
                ->verify($callback);

            $this->fail(
                'Expected a provider communication failure.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa payment verification request failed.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $payment->id,
            $callback->fresh()->payment_id
        );

        $this->assertSame(
            $attempt->id,
            $callback->fresh()->payment_attempt_id
        );

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertFalse(
            $callback->fresh()->processed
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );
    }
}
