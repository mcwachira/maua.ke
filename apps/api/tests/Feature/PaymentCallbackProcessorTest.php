<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Models\PaymentTransaction;
use App\Services\Payments\Mpesa\MpesaCallbackVerificationService;
use App\Services\Payments\PaymentCallbackProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentCallbackProcessorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public static function unsupportedEvents(): array
    {
        return [
            'legacy success event' => [
                'payment.completed',
                '0',
            ],
            'legacy cancellation event' => [
                'payment.failed',
                '1032',
            ],
            'unsupported verified event' => [
                'mpesa.stk.verified',
                '0',
            ],
            'missing event type' => [
                null,
                '0',
            ],
        ];
    }

    /**
     * Unsupported events must never trigger financial
     * state changes or independent verification.
     */
    #[DataProvider('unsupportedEvents')]
    public function test_unsupported_events_cannot_change_financial_state(
        ?string $eventType,
        string $resultCode
    ): void {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'currency' => 'KES',
            'total_minor' => 400000,
        ]);

        $payment = Payment::factory()->for($order)->create([
            'provider' => PaymentProvider::Mpesa,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'status' => PaymentStatus::Processing,
            'paid_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'ws_CO_LEGACY_EVENT_123',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
            'started_at' => now()->subMinute(),
            'completed_at' => null,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => $attempt->provider_reference,
            'event_type' => $eventType,
            'payload' => [
                'result_code' => $resultCode,
            ],
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldNotReceive('verify');

        app(PaymentCallbackProcessor::class)
            ->process($callback);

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

    /**
     * Supported M-Pesa callbacks must be delegated
     * to the independent verification service.
     */
    public function test_delegates_unverified_mpesa_callback(): void
    {
        $callback = PaymentCallback::factory()->create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Mpesa,
            'event_type' => 'mpesa.stk.unverified',
            'processed' => false,
            'processed_at' => null,
        ]);

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldReceive('verify')
            ->once()
            ->with(
                Mockery::on(
                    fn (PaymentCallback $actual): bool => $actual->is($callback)
                        && ! $actual->processed
                )
            );

        app(PaymentCallbackProcessor::class)
            ->process($callback);

        $this->assertFalse($callback->fresh()->processed);

        $this->assertNull($callback->fresh()->payment_id);

        $this->assertNull(
            $callback->fresh()->payment_attempt_id
        );

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_skips_already_processed_callback(): void
    {
        $callback = PaymentCallback::factory()->create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Mpesa,
            'event_type' => 'mpesa.stk.unverified',
            'processed' => true,
            'processed_at' => now(),
        ]);

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldNotReceive('verify');

        app(PaymentCallbackProcessor::class)
            ->process($callback);

        $this->assertTrue($callback->fresh()->processed);

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_skips_callbacks_from_unsupported_providers(): void
    {
        $callback = PaymentCallback::factory()->create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Paystack,
            'event_type' => 'mpesa.stk.unverified',
            'processed' => false,
            'processed_at' => null,
        ]);

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldNotReceive('verify');

        app(PaymentCallbackProcessor::class)
            ->process($callback);

        $this->assertFalse($callback->fresh()->processed);

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    /**
     * The processor must not trust a stale model instance.
     */
    public function test_reloads_callback_before_processing(): void
    {
        $callback = PaymentCallback::factory()->create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Mpesa,
            'event_type' => 'mpesa.stk.unverified',
            'processed' => false,
            'processed_at' => null,
        ]);

        // Update the persisted record while retaining
        // the original stale model instance.
        PaymentCallback::query()
            ->whereKey($callback->id)
            ->update([
                'processed' => true,
                'processed_at' => now(),
            ]);

        $this->assertFalse($callback->processed);

        $verification = $this->mock(
            MpesaCallbackVerificationService::class
        );

        $verification->shouldNotReceive('verify');

        app(PaymentCallbackProcessor::class)
            ->process($callback);

        $this->assertTrue($callback->fresh()->processed);

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    /**
     * Retain the database-level protection against duplicate
     * captured transactions for the same payment attempt.
     */
    public function test_payment_attempt_cannot_have_two_captured_transactions(): void
    {
        $payment = Payment::factory()->create();

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'attempt_number' => 1,
        ]);

        PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured,
        ]);

        $this->expectException(QueryException::class);

        PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured,
        ]);
    }
}
