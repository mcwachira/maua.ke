<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Models\User;
use App\Services\Payments\Mpesa\MpesaCallbackVerificationService;
use App\Services\Payments\PaymentCallbackProcessor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MpesaCallbackReceptionTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT_REFERENCE = 'ws_CO_test123456';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.callback_token' => str_repeat('a', 64),
        ]);

        Http::preventStrayRequests();

        Http::fake();
    }

    /**
     * Generate the callback endpoint using a test token.
     */
    private function callbackUrl(?string $token = null): string
    {
        return '/api/v1/payments/mpesa/callback/'
            .($token ?? str_repeat('a', 64));
    }

    /**
     * Create a representative callback notification.
     */
    private function callbackPayload(
        mixed $resultCode = 0,
        ?array $metadata = null
    ): array {
        $callback = [
            'MerchantRequestID' => 'merchant-test-123',
            'CheckoutRequestID' => self::CHECKOUT_REFERENCE,
            'ResultCode' => $resultCode,
            'ResultDesc' => 'Provider reported an outcome.',
        ];

        if ($metadata !== null) {
            $callback['CallbackMetadata'] = [
                'Item' => $metadata,
            ];
        }

        return [
            'Body' => [
                'stkCallback' => $callback,
            ],
        ];
    }

    /**
     * Representative successful transaction metadata.
     *
     * The fields are deliberately not in the usual order.
     */
    private function successfulMetadata(): array
    {
        return [
            [
                'Name' => 'PhoneNumber',
                'Value' => 254712345678,
            ],
            [
                'Name' => 'Balance',
            ],
            [
                'Name' => 'MpesaReceiptNumber',
                'Value' => 'TEST123ABC',
            ],
            [
                'Name' => 'TransactionDate',
                'Value' => 20261212103000,
            ],
            [
                'Name' => 'Amount',
                'Value' => 4000,
            ],
            [
                'Name' => 'UnknownField',
                'Value' => 'Should not be stored',
            ],
        ];
    }

    /**
     * A successful notification must be stored without
     * automatically confirming the financial transaction.
     */
    public function test_stores_success_notification_without_confirming_payment(): void
    {
        // Reception must not automatically invoke
        // payment processing or independent verification.
        $processor = $this->mock(
            PaymentCallbackProcessor::class
        );

        $processor->shouldNotReceive('process');

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldNotReceive('verify');

        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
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
                'amount_minor' => 400000,
                'provider' => PaymentProvider::Mpesa,
                'provider_reference' => self::CHECKOUT_REFERENCE,
                'status' => PaymentAttemptStatus::Processing,
                'started_at' => now(),
                'completed_at' => null,
            ]);

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload(
                0,
                $this->successfulMetadata()
            ),
            [
                'X-Diagnostic-Secret' => 'sensitive-test-header',
            ]
        )
            ->assertOk()
            ->assertJson([
                'ResultCode' => 0,
                'ResultDesc' => 'Accepted',
            ]);

        $this->assertDatabaseCount('payment_callbacks', 1);

        $callback = PaymentCallback::query()->sole();

        $this->assertSame(
            PaymentProvider::Mpesa,
            $callback->provider
        );

        $this->assertSame(
            self::CHECKOUT_REFERENCE,
            $callback->provider_reference
        );

        $this->assertSame(
            'mpesa.stk.unverified',
            $callback->event_type
        );

        $this->assertFalse($callback->processed);

        $this->assertNull($callback->processed_at);

        $this->assertNull($callback->payment_id);

        $this->assertNull($callback->payment_attempt_id);

        $this->assertNull($callback->headers);

        $this->assertEquals([
            'merchant_request_id' => 'merchant-test-123',
            'checkout_request_id' => self::CHECKOUT_REFERENCE,
            'result_code' => '0',
            'amount_minor' => 400000,
            'receipt_number' => 'TEST123ABC',
            'transaction_date' => '20261212103000',
            'phone_last_four' => '5678',
        ], $callback->payload);

        $this->assertArrayNotHasKey(
            'stk_query_observation',
            $callback->payload
        );

        $this->assertArrayNotHasKey(
            'financial_assessment',
            $callback->payload
        );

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

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );

        Http::assertNothingSent();
    }

    /**
     * A callback may arrive before we have saved
     * the corresponding provider reference.
     */
    public function test_stores_unmatched_cancellation_without_metadata(): void
    {
        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload(1032)
        )->assertOk();

        $callback = PaymentCallback::query()->sole();

        $this->assertSame(
            '1032',
            $callback->payload['result_code']
        );

        $this->assertNull(
            $callback->payload['amount_minor']
        );

        $this->assertNull(
            $callback->payload['receipt_number']
        );

        $this->assertNull($callback->payment_id);

        $this->assertNull($callback->payment_attempt_id);

        $this->assertFalse($callback->processed);

        $this->assertDatabaseCount('payments', 0);

        $this->assertDatabaseCount('payment_attempts', 0);
    }

    /**
     * Preserve duplicate and conflicting notifications
     * for later financial reconciliation.
     */
    public function test_preserves_duplicate_and_conflicting_notifications(): void
    {
        $success = $this->callbackPayload(
            0,
            $this->successfulMetadata()
        );

        $this->postJson(
            $this->callbackUrl(),
            $success
        )->assertOk();

        $this->postJson(
            $this->callbackUrl(),
            $success
        )->assertOk();

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload(1032)
        )->assertOk();

        // The checkout reference identifies the attempt,
        // not an individually unique callback delivery.
        $this->assertDatabaseCount(
            'payment_callbacks',
            3
        );

        $this->assertSame(
            3,
            PaymentCallback::query()
                ->where(
                    'provider_reference',
                    self::CHECKOUT_REFERENCE
                )
                ->where('processed', false)
                ->count()
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            0
        );
    }

    /**
     * Incomplete success notifications must remain unverified.
     */
    public function test_preserves_incomplete_success_as_unverified(): void
    {
        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload(0)
        )->assertOk();

        $callback = PaymentCallback::query()->sole();

        $this->assertSame(
            '0',
            $callback->payload['result_code']
        );

        $this->assertNull(
            $callback->payload['amount_minor']
        );

        $this->assertNull(
            $callback->payload['receipt_number']
        );

        $this->assertFalse($callback->processed);
    }

    /**
     * Preserve fractional reported amounts without
     * rounding them to match the expected payment.
     */
    public function test_preserves_fractional_reported_amount(): void
    {
        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload(0, [
                [
                    'Name' => 'Amount',
                    'Value' => 4000.50,
                ],
            ])
        )->assertOk();

        $callback = PaymentCallback::query()->sole();

        $this->assertSame(
            400050,
            $callback->payload['amount_minor']
        );

        $this->assertFalse($callback->processed);
    }

    /**
     * Reject requests with an incorrect access token.
     */
    public function test_rejects_incorrect_callback_token(): void
    {
        $this->postJson(
            $this->callbackUrl(str_repeat('b', 64)),
            $this->callbackPayload()
        )->assertNotFound();

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Fail closed when no callback token is configured.
     */
    public function test_rejects_missing_callback_configuration(): void
    {
        config([
            'services.mpesa.callback_token' => null,
        ]);

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload()
        )->assertNotFound();

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Production callback reception remains disabled.
     */
    public function test_rejects_production_callback_reception(): void
    {
        config([
            'services.mpesa.environment' => 'production',
        ]);

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload()
        )->assertNotFound();

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Reject malformed JSON without creating a record.
     */
    public function test_rejects_malformed_json(): void
    {
        $this->call(
            'POST',
            $this->callbackUrl(),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            '{"Body":'
        )->assertStatus(400);

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Only JSON notifications are supported.
     */
    public function test_rejects_non_json_content_type(): void
    {
        $this->post(
            $this->callbackUrl(),
            ['result_code' => 0],
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ]
        )->assertStatus(415);

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Reject requests exceeding the application payload limit.
     */
    public function test_rejects_oversized_payload(): void
    {
        $body = json_encode([
            'padding' => str_repeat('x', 16384),
        ]);

        $this->call(
            'POST',
            $this->callbackUrl(),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $body
        )->assertStatus(413);

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Reject invalid callback structures and financial values.
     */
    #[DataProvider('invalidCallbackPayloads')]
    public function test_rejects_invalid_callback_payload(
        string $field,
        mixed $value
    ): void {
        $payload = $this->callbackPayload(
            0,
            $this->successfulMetadata()
        );

        data_set($payload, $field, $value);

        $this->postJson(
            $this->callbackUrl(),
            $payload
        )->assertStatus(422);

        $this->assertDatabaseCount(
            'payment_callbacks',
            0
        );
    }

    /**
     * Invalid callback scenarios.
     */
    public static function invalidCallbackPayloads(): array
    {
        return [
            'invalid callback structure' => [
                'Body.stkCallback',
                [],
            ],

            'boolean result code' => [
                'Body.stkCallback.ResultCode',
                false,
            ],

            'noncanonical result code' => [
                'Body.stkCallback.ResultCode',
                '00',
            ],

            'invalid checkout reference' => [
                'Body.stkCallback.CheckoutRequestID',
                'invalid reference!',
            ],

            'missing merchant request ID' => [
                'Body.stkCallback.MerchantRequestID',
                null,
            ],

            'malformed metadata' => [
                'Body.stkCallback.CallbackMetadata.Item',
                'invalid',
            ],

            'duplicate amount fields' => [
                'Body.stkCallback.CallbackMetadata.Item',
                [
                    [
                        'Name' => 'Amount',
                        'Value' => 4000,
                    ],
                    [
                        'Name' => 'Amount',
                        'Value' => 100,
                    ],
                ],
            ],

            'sub-cent amount' => [
                'Body.stkCallback.CallbackMetadata.Item',
                [
                    [
                        'Name' => 'Amount',
                        'Value' => 1.001,
                    ],
                ],
            ],
        ];
    }

    /**
     * Verify that the callback endpoint is rate limited.
     */
    public function test_callback_endpoint_is_rate_limited(): void
    {
        // Reduce the limit for this test only.
        RateLimiter::for(
            'mpesa-callbacks',
            fn (Request $request) => Limit::perMinute(1)
                ->by($request->ip())
        );

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload()
        )->assertOk();

        $this->postJson(
            $this->callbackUrl(),
            $this->callbackPayload()
        )->assertStatus(429);

        $this->assertDatabaseCount(
            'payment_callbacks',
            1
        );
    }
}
