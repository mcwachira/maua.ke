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
use PHPUnit\Framework\Attributes\DataProvider;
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
            'services.mpesa.party_b' => '174379',
            'services.mpesa.transaction_type' => 'CustomerPayBillOnline',
        ]);

        Http::preventStrayRequests();
    }

    /**
     * Create an unresolved payment with accepted STK Push evidence.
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

    /**
     * Verification must not change financial state.
     */
    private function assertUncaptured(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        PaymentCallback $callback
    ): void {
        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->fresh()->status
        );

        $this->assertNull($attempt->fresh()->completed_at);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertNull($payment->fresh()->paid_at);

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertFalse($callback->fresh()->processed);

        $this->assertNull($callback->fresh()->processed_at);

        $this->assertDatabaseCount('payment_transactions', 0);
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
                // External HTTP requests must occur
                // outside database transactions.
                $this->assertSame(0, DB::transactionLevel());

                // Associations must be persisted first.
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

        $observation = $callback->payload['stk_query_observation'];

        $this->assertSame('paid', $observation['status']);

        $this->assertSame('0', $observation['result_code']);

        $this->assertSame(
            self::CHECKOUT_REFERENCE,
            $observation['provider_reference']
        );

        $assessment = $callback->payload['financial_assessment'];

        $this->assertSame(
            'awaiting_financial_evidence',
            $assessment['status']
        );

        $this->assertSame(
            400000,
            $assessment['expected_amount_minor']
        );

        $this->assertSame(
            400000,
            $assessment['reported_amount_minor']
        );

        $this->assertSame('KES', $assessment['currency']);

        $this->assertTrue(
            $assessment['callback_reports_success']
        );

        $this->assertTrue(
            $assessment['query_reports_success']
        );

        $this->assertSame([], $assessment['issues']);

        $this->assertFalse($assessment['capture_authorized']);

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_early_callback_can_be_correlated_later(): void
    {
        [, $payment, $attempt, $callback] =
            $this->createFixture();

        $response = $attempt->response_payload;

        // The callback arrives before provider acceptance
        // has been persisted.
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

        $this->assertNull($callback->fresh()->payment_id);

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );

        // The provider acceptance is subsequently persisted.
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
            $callback->fresh()->payload['financial_assessment']['capture_authorized']
        );

        $this->assertFalse($callback->fresh()->processed);
    }

    public function test_rejects_mismatched_merchant_reference(): void
    {
        [, , , $callback] = $this->createFixture();

        $payload = $callback->payload;

        $payload['merchant_request_id'] = 'different-merchant-request';

        $callback->update(['payload' => $payload]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldNotReceive('verifyPayment');

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertNull($callback->fresh()->payment_id);

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertFalse($callback->fresh()->processed);
    }

    public static function changedMerchantConfigurations(): array
    {
        return [
            'changed shortcode' => [
                'services.mpesa.shortcode',
                '600123',
            ],
            'changed receiving party' => [
                'services.mpesa.party_b',
                '600123',
            ],
            'changed transaction type' => [
                'services.mpesa.transaction_type',
                'CustomerBuyGoodsOnline',
            ],
        ];
    }

    #[DataProvider('changedMerchantConfigurations')]
    public function test_rejects_changed_merchant_configuration(
        string $key,
        string $value
    ): void {
        [, , , $callback] = $this->createFixture();

        config([$key => $value]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldNotReceive('verifyPayment');

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertNull($callback->fresh()->payment_id);

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );
    }

    public function test_supports_matching_buy_goods_merchant_context(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        // Synthetic configuration representing a Till
        // whose receiving party differs from the API shortcode.
        config([
            'services.mpesa.shortcode' => '600123',
            'services.mpesa.party_b' => '700456',
            'services.mpesa.transaction_type' => 'CustomerBuyGoodsOnline',
        ]);

        $request = $attempt->request_payload;

        $request['BusinessShortCode'] = '600123';
        $request['PartyB'] = '700456';
        $request['TransactionType'] = 'CustomerBuyGoodsOnline';

        $attempt->update(['request_payload' => $request]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn($this->verificationResult());

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertSame(
            $payment->id,
            $callback->fresh()->payment_id
        );

        $this->assertSame(
            $attempt->id,
            $callback->fresh()->payment_attempt_id
        );

        $this->assertSame(
            'awaiting_financial_evidence',
            $callback->fresh()->payload['financial_assessment']['status']
        );

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public static function financialEvidenceScenarios(): array
    {
        return [
            'incorrect amount' => [
                'amount_minor',
                399999,
                'amount_mismatch',
            ],
            'missing amount' => [
                'amount_minor',
                null,
                'missing_callback_amount',
            ],
            'missing receipt' => [
                'receipt_number',
                null,
                'missing_receipt_number',
            ],
            'invalid receipt' => [
                'receipt_number',
                'INVALID RECEIPT!',
                'invalid_receipt_number',
            ],
            'incorrect phone suffix' => [
                'phone_last_four',
                '9999',
                'phone_mismatch',
            ],
            'missing phone' => [
                'phone_last_four',
                null,
                'missing_callback_phone',
            ],
            'invalid calendar date' => [
                'transaction_date',
                '20260230103000',
                'invalid_transaction_date',
            ],
            'missing transaction date' => [
                'transaction_date',
                null,
                'missing_transaction_date',
            ],
            'noncanonical result code' => [
                'result_code',
                '00',
                'invalid_callback_result_code',
            ],
        ];
    }

    #[DataProvider('financialEvidenceScenarios')]
    public function test_financial_inconsistencies_require_review(
        string $field,
        mixed $value,
        string $expectedIssue
    ): void {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $payload = $callback->payload;

        $payload[$field] = $value;

        $callback->update(['payload' => $payload]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn($this->verificationResult());

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $assessment =
            $callback->fresh()->payload['financial_assessment'];

        $this->assertSame(
            'requires_review',
            $assessment['status']
        );

        $this->assertContains(
            $expectedIssue,
            $assessment['issues']
        );

        $this->assertFalse($assessment['capture_authorized']);

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_inconclusive_query_remains_unresolved(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        // The callback reports success, but the independent
        // query reports an inconclusive cancellation outcome.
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

        $payload = $callback->fresh()->payload;

        $this->assertSame(
            'unknown',
            $payload['stk_query_observation']['status']
        );

        $this->assertSame(
            '1032',
            $payload['stk_query_observation']['result_code']
        );

        $assessment = $payload['financial_assessment'];

        $this->assertSame(
            'requires_review',
            $assessment['status']
        );

        $this->assertContains(
            'conflicting_result_codes',
            $assessment['issues']
        );

        $this->assertTrue(
            $assessment['callback_reports_success']
        );

        $this->assertFalse(
            $assessment['query_reports_success']
        );

        $this->assertFalse($assessment['capture_authorized']);

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_matching_timeout_outcomes_remain_unresolved(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        // Reproduce the actual sandbox outcome received
        // during the Maua.ke integration test.
        $payload = $callback->payload;

        $payload['result_code'] = '1037';
        $payload['amount_minor'] = null;
        $payload['receipt_number'] = null;
        $payload['transaction_date'] = null;
        $payload['phone_last_four'] = null;

        $callback->update(['payload' => $payload]);

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn(
                $this->verificationResult(
                    PaymentVerificationStatus::Unknown,
                    '1037'
                )
            );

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
            '1037',
            $callback->payload['stk_query_observation']['result_code']
        );

        $assessment = $callback->payload['financial_assessment'];

        $this->assertSame('unresolved', $assessment['status']);

        $this->assertNull($assessment['reported_amount_minor']);

        $this->assertFalse(
            $assessment['callback_reports_success']
        );

        $this->assertFalse(
            $assessment['query_reports_success']
        );

        $this->assertSame([], $assessment['issues']);

        $this->assertFalse($assessment['capture_authorized']);

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_paid_status_without_consistent_query_evidence_requires_review(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: self::CHECKOUT_REFERENCE,
            status: PaymentVerificationStatus::Paid,
            queriedAt: CarbonImmutable::now('UTC'),
            resultCode: '0',
            payload: [
                'CheckoutRequestID' => self::CHECKOUT_REFERENCE,
                'ResponseCode' => '0',
                'ResultCode' => '1037',
            ]
        );

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturn($result);

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $assessment =
            $callback->fresh()->payload['financial_assessment'];

        $this->assertSame(
            'requires_review',
            $assessment['status']
        );

        $this->assertContains(
            'inconsistent_query_evidence',
            $assessment['issues']
        );

        $this->assertFalse(
            $assessment['query_reports_success']
        );

        $this->assertFalse($assessment['capture_authorized']);

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_discards_query_result_when_attempt_changes(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturnUsing(function () use (
                $attempt
            ): PaymentVerificationResult {
                $response = $attempt->response_payload;

                $response['MerchantRequestID'] =
                    'changed-merchant';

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

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_discards_query_result_when_callback_association_changes(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

        $provider = $this->mock(MpesaProvider::class);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with(self::CHECKOUT_REFERENCE)
            ->andReturnUsing(function () use (
                $callback
            ): PaymentVerificationResult {
                // Simulate an association change while
                // the independent query is running.
                $callback->fresh()->update([
                    'payment_id' => null,
                ]);

                return $this->verificationResult();
            });

        app(MpesaCallbackVerificationService::class)
            ->verify($callback);

        $this->assertNull($callback->fresh()->payment_id);

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->fresh()->payload
        );

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_rejects_mismatched_query_response_reference(): void
    {
        [$order, $payment, $attempt, $callback] =
            $this->createFixture();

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

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }

    public function test_provider_failure_preserves_correlated_callback(): void
    {
        [$order, $payment, $attempt, $callback] =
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

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->fresh()->payload
        );

        $this->assertUncaptured(
            $order,
            $payment,
            $attempt,
            $callback
        );
    }
}
