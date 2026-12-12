<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payments\Mpesa\MpesaAccessTokenService;
use App\Services\Payments\PaymentAttemptService;
use App\Services\Payments\PaymentInitiationService;
use App\Services\Payments\PaymentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class PaymentInitiationServiceTest extends TestCase
{
    use DatabaseMigrations;

    private const ENDPOINT =
        'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.party_b' => '174379',
            'services.mpesa.transaction_type' => 'CustomerPayBillOnline',
            'services.mpesa.passkey' => 'test-passkey',
            'services.mpesa.callback_url' => 'https://example.com/api/payments/mpesa/callback',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
        ]);

        Http::preventStrayRequests();
    }

    /**
     * Create a valid payment attempt using our existing services.
     *
     * @return array{User, PaymentAttempt}
     */
    private function pendingAttempt(): array
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = app(PaymentService::class)
            ->getOrCreatePayment(
                $user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa
            );

        $attempt = app(PaymentAttemptService::class)
            ->createAttempt($user, $payment);

        return [$user, $attempt];
    }

    private function fakeAuthentication(int $times = 1): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->times($times)
            ->andReturn('test-access-token');
    }

    private function fakeAcceptedResponse(): void
    {
        Http::fake([
            self::ENDPOINT => Http::response([
                'MerchantRequestID' => 'merchant-test-123',
                'CheckoutRequestID' => 'ws_CO_test123456',
                'ResponseCode' => '0',
            ], 200),
        ]);
    }

    public function test_reserves_submission_before_http_and_records_acceptance(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->fakeAuthentication();

        Http::fake([
            self::ENDPOINT => function (Request $request) use (
                $user,
                $attempt
            ) {
                // The reservation must already exist.
                $reserved = $attempt->fresh();

                $this->assertSame(
                    PaymentAttemptStatus::Processing,
                    $reserved->status
                );

                $this->assertNotNull($reserved->started_at);

                $this->assertSame(
                    PaymentStatus::Processing,
                    $reserved->payment->status
                );

                // No database transaction may remain open.
                $this->assertSame(0, DB::transactionLevel());

                $this->assertSame(
                    'A'.$attempt->id,
                    $request['AccountReference']
                );

                $this->assertSame(4000, $request['Amount']);

                $this->assertDatabaseHas('payment_transactions', [
                    'payment_attempt_id' => $attempt->id,
                    'type' => 'initiated',
                ]);

                // Simulate another submission arriving while
                // the first HTTP request is in progress.
                try {
                    app(PaymentInitiationService::class)
                        ->initiate(
                            $user,
                            $attempt,
                            '0712345678'
                        );

                    $this->fail(
                        'Duplicate submission should be rejected.'
                    );
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey(
                        'payment',
                        $exception->errors()
                    );
                }

                return Http::response([
                    'MerchantRequestID' => 'merchant-test-123',
                    'CheckoutRequestID' => 'ws_CO_test123456',
                    'ResponseCode' => '0',
                ], 200);
            },
        ]);

        $result = app(PaymentInitiationService::class)
            ->initiate(
                $user,
                $attempt,
                '0712345678'
            );

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $result->status
        );

        $this->assertSame(
            'ws_CO_test123456',
            $result->provider_reference
        );

        $this->assertSame([
            'MerchantRequestID' => 'merchant-test-123',
            'CheckoutRequestID' => 'ws_CO_test123456',
            'ResponseCode' => '0',
        ], $result->response_payload);

        $this->assertNotNull($result->started_at);

        $this->assertNull($result->completed_at);

        $this->assertSame(
            PaymentStatus::Processing,
            $result->payment->status
        );

        $this->assertNull($result->payment->paid_at);

        $this->assertSame(
            'pending',
            $result->payment->order->payment_status
        );

        $this->assertDatabaseCount('payment_transactions', 2);

        $this->assertDatabaseHas('payment_transactions', [
            'payment_attempt_id' => $attempt->id,
            'type' => 'processing',
            'provider_reference' => 'ws_CO_test123456',
        ]);

        $this->assertDatabaseMissing('payment_transactions', [
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured->value,
        ]);

        $this->assertSame(
            '5678',
            $result->request_payload['phone_last_four']
        );

        $this->assertArrayNotHasKey(
            'Password',
            $result->request_payload
        );

        $this->assertArrayNotHasKey(
            'PhoneNumber',
            $result->request_payload
        );

        $this->assertArrayNotHasKey(
            'CallBackURL',
            $result->request_payload
        );

        Http::assertSentCount(1);
    }

    public function test_cannot_resubmit_an_accepted_attempt(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->fakeAuthentication();

        $this->fakeAcceptedResponse();

        $service = app(PaymentInitiationService::class);

        $service->initiate(
            $user,
            $attempt,
            '0712345678'
        );

        // Deliberately reuse the original stale model.
        try {
            $service->initiate(
                $user,
                $attempt,
                '0712345678'
            );

            $this->fail(
                'Expected duplicate submission to be rejected.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'payment',
                $exception->errors()
            );
        }

        Http::assertSentCount(1);

        $this->assertDatabaseCount('payment_transactions', 2);
    }

    public function test_user_cannot_submit_another_users_attempt(): void
    {
        [, $attempt] = $this->pendingAttempt();

        $anotherUser = User::factory()->create();

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        try {
            app(PaymentInitiationService::class)
                ->initiate(
                    $anotherUser,
                    $attempt,
                    '0712345678'
                );

            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(
                'You are not authorized to pay for this order.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        $this->assertDatabaseCount('payment_transactions', 0);

        Http::assertNothingSent();
    }

    public function test_rejects_inconsistent_payment_amount(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $attempt->update([
            'amount_minor' => 100,
        ]);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        try {
            app(PaymentInitiationService::class)
                ->initiate(
                    $user,
                    $attempt,
                    '0712345678'
                );

            $this->fail('Expected invalid amount rejection.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The payment amount is invalid.'],
                $exception->errors()['payment']
            );
        }

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        Http::assertNothingSent();

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_invalid_phone_does_not_reserve_submission(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        try {
            app(PaymentInitiationService::class)
                ->initiate(
                    $user,
                    $attempt,
                    '12345'
                );

            $this->fail('Expected invalid phone rejection.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid Kenyan mobile phone number.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $attempt->fresh()->payment->status
        );

        $this->assertNull($attempt->fresh()->started_at);

        $this->assertDatabaseCount('payment_transactions', 0);

        Http::assertNothingSent();
    }

    public function test_authentication_failure_does_not_reserve_submission(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'M-Pesa authentication failed.'
                )
            );

        Http::fake();

        try {
            app(PaymentInitiationService::class)
                ->initiate(
                    $user,
                    $attempt,
                    '0712345678'
                );

            $this->fail('Expected authentication failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa authentication failed.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $attempt->fresh()->payment->status
        );

        $this->assertNull($attempt->fresh()->started_at);

        $this->assertDatabaseCount('payment_transactions', 0);

        Http::assertNothingSent();
    }

    public function test_unknown_submission_remains_unresolved_and_cannot_be_resent(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->fakeAuthentication();

        $requestCount = 0;

        Http::fake(function () use (&$requestCount) {
            $requestCount++;

            throw new ConnectionException(
                'Sensitive network information.'
            );
        });

        $service = app(PaymentInitiationService::class);

        try {
            $service->initiate(
                $user,
                $attempt,
                '0712345678'
            );

            $this->fail('Expected unknown submission outcome.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa STK Push outcome is unknown.',
                $exception->getMessage()
            );
        }

        $unresolved = $attempt->fresh();

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $unresolved->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $unresolved->payment->status
        );

        $this->assertSame(
            'submission_unknown',
            $unresolved->failure_code
        );

        $this->assertNotNull($unresolved->started_at);

        $this->assertNull($unresolved->completed_at);

        $this->assertNull($unresolved->provider_reference);

        $this->assertNull($unresolved->response_payload);

        $this->assertDatabaseCount('payment_transactions', 1);

        // A repeated submission must not resend the request.
        try {
            $service->initiate(
                $user,
                $attempt,
                '0712345678'
            );

            $this->fail(
                'Unresolved submission should not be resent.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'payment',
                $exception->errors()
            );
        }

        $this->assertSame(1, $requestCount);

        $this->assertDatabaseCount('payment_transactions', 1);
    }

    public function test_duplicate_provider_reference_cannot_be_assigned_to_another_attempt(): void
    {
        [$firstUser, $firstAttempt] = $this->pendingAttempt();

        [$secondUser, $secondAttempt] = $this->pendingAttempt();

        $this->fakeAuthentication(2);

        // Both provider responses deliberately contain the same ID.
        $this->fakeAcceptedResponse();

        $service = app(PaymentInitiationService::class);

        $service->initiate(
            $firstUser,
            $firstAttempt,
            '0712345678'
        );

        try {
            $service->initiate(
                $secondUser,
                $secondAttempt,
                '0712345678'
            );

            $this->fail('Expected provider reference conflict.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa STK Push outcome is unknown.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            'ws_CO_test123456',
            $firstAttempt->fresh()->provider_reference
        );

        $this->assertNull(
            $secondAttempt->fresh()->provider_reference
        );

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $secondAttempt->fresh()->status
        );

        $this->assertSame(
            'submission_unknown',
            $secondAttempt->fresh()->failure_code
        );

        $this->assertDatabaseCount('payment_transactions', 3);

        Http::assertSentCount(2);
    }

    public function test_rejects_initiation_inside_existing_transaction(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        try {
            DB::transaction(function () use ($user, $attempt) {
                app(PaymentInitiationService::class)
                    ->initiate(
                        $user,
                        $attempt,
                        '0712345678'
                    );
            });

            $this->fail(
                'Expected nested transaction rejection.'
            );
        } catch (LogicException $exception) {
            $this->assertSame(
                'Payment initiation cannot run inside a database transaction.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        $this->assertDatabaseCount('payment_transactions', 0);

        Http::assertNothingSent();
    }

    public function test_revalidates_order_after_authentication(): void
    {
        [$user, $attempt] = $this->pendingAttempt();

        $order = $attempt->payment->order;

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturnUsing(function () use ($order) {
                // Simulate a state change while authentication
                // is taking place.
                $order->update([
                    'status' => 'cancelled',
                ]);

                return 'test-access-token';
            });

        Http::fake();

        try {
            app(PaymentInitiationService::class)
                ->initiate(
                    $user,
                    $attempt,
                    '0712345678'
                );

            $this->fail('Expected order eligibility failure.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This order is not eligible for payment.'],
                $exception->errors()['order']
            );
        }

        $this->assertSame(
            'cancelled',
            $order->fresh()->status
        );

        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $attempt->fresh()->status
        );

        $this->assertNull($attempt->fresh()->started_at);

        $this->assertDatabaseCount('payment_transactions', 0);

        Http::assertNothingSent();
    }
}
