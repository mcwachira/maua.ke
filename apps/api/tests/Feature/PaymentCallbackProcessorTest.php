<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentCallbackProcessor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentCallbackProcessorTest extends TestCase
{
    use RefreshDatabase;

    public static function malformedResultCodes(): array
    {
        return [
            'invalid string' => ['invalid'],
            'empty string' => [''],
            'boolean false' => [false],
            'boolean true' => [true],
            'decimal number' => [0.5],
            'negative integer' => [-1],
            'negative string' => ['-1'],
            'whitespace' => [' '],
            'decimal string' => ['0.5'],
            'alphanumeric string' => ['0abc'],
            'empty array' => [[]],
            'non-empty array' => [[0]],
            'double zero' => ['00'],
            'multiple zeros' => ['000'],
            'leading zero failure code' => ['01032'],
            'positive sign' => ['+0'],
            'leading whitespace' => [' 0'],
            'trailing whitespace' => ['0 '],
        ];
    }

    public static function successfulResultCodes(): array
    {
        return [
            'integer zero' => [0],
            'string zero' => ['0'],
        ];
    }

    public static function cancellationResultCodes(): array
    {
        return [
            'integer cancellation code' => [1032],
            'string cancellation code' => ['1032'],
        ];
    }

    public function test_successful_callback_marks_payment_attempt_as_succeeded(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $attempt->refresh();

        $this->assertSame(
            PaymentAttemptStatus::Succeeded,
            $attempt->status
        );
    }

    #[DataProvider('successfulResultCodes')]
    public function test_successful_callback_marks_payment_as_paid(
        int|string $resultCode
    ): void {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $order = $payment->order;

        $this->assertSame('pending', $order->payment_status);
        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => $resultCode,
                'result_description' => 'Success',
            ],

        ]);
        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $payment->refresh();
        $order->refresh();

        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('paid', $order->payment_status);

    }

    public function test_successful_callback_creates_captured_transaction(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $this->assertDatabaseHas('payment_transactions', [
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => 'captured',
            'provider_reference' => 'WS_CO_123456',
            'amount_minor' => 400000,
            'currency' => 'KES',
        ]);
    }

    public function test_successful_callback_marks_callback_as_processed(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_123456',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
            'processed' => false,
            'processed_at' => null,
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $callback->refresh();

        $this->assertTrue($callback->processed);
        $this->assertNotNull($callback->processed_at);
    }

    public function test_processing_the_same_callback_twice_does_not_duplicate_transactions(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_123',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_123',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);
        $processor->process($callback);

        $this->assertDatabaseCount('payment_transactions', 1);
    }

    #[DataProvider('cancellationResultCodes')]
    public function test_cancellation_callback_marks_payment_attempt_as_cancelled(
        int|string $resultCode
    ): void {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
            'paid_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_CANCELLED_123',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Processing,
            'completed_at' => null,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_CANCELLED_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => $resultCode,
                'result_description' => 'Request cancelled by user.',
            ],
        ]);

        $processor = app(PaymentCallbackProcessor::class);

        $processor->process($callback);

        $attempt->refresh();

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            'Request cancelled by user.',
            $attempt->failure_message
        );

        $this->assertNotNull($attempt->completed_at);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertNull($payment->fresh()->paid_at);
    }

    public function test_cancellation_callback_creates_cancelled_transaction(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_FAILED_TXN_123',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_FAILED_TXN_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $this->assertDatabaseHas('payment_transactions', [
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => 'cancelled',
            'provider_reference' => 'WS_CO_FAILED_TXN_123',
            'amount_minor' => 400000,
            'currency' => 'KES',
        ]);
    }

    public function test_failed_callback_is_marked_as_processed(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_FAILED_PROCESSED_123',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_FAILED_PROCESSED_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
            'processed' => false,
            'processed_at' => null,
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $callback->refresh();

        $this->assertTrue($callback->processed);
        $this->assertNotNull($callback->processed_at);
        $this->assertNull($callback->processing_error);
    }

    public function test_failed_callback_does_not_mark_overall_payment_as_failed(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_RETRY_123',
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_RETRY_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($callback);

        $payment->refresh();

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);
    }

    public function test_two_successful_callbacks_for_same_attempt_do_not_duplicate_captured_transactions(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_EVENT_123',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callbackData = [
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_EVENT_123',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
        ];

        $firstCallback = PaymentCallback::factory()->create($callbackData);
        $secondCallback = PaymentCallback::factory()->create($callbackData);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($firstCallback);
        $processor->process($secondCallback);

        $this->assertDatabaseCount('payment_transactions', 1);
    }

    public function test_failure_callback_cannot_reverse_a_successful_attempt(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_OUT_OF_ORDER_123',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $successfulCallback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_OUT_OF_ORDER_123',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
        ]);

        $failureCallback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_OUT_OF_ORDER_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($successfulCallback);
        $processor->process($failureCallback);

        $attempt->refresh();
        $payment->refresh();

        $this->assertSame(
            PaymentAttemptStatus::Succeeded,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->status
        );

        $this->assertDatabaseCount('payment_transactions', 1);
    }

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

    public function test_processing_error_is_recorded_when_payment_attempt_is_missing(): void
    {
        $callback = PaymentCallback::factory()->create([
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'MISSING_ATTEMPT_123',
            'payload' => [
                'result_code' => 0,
                'result_description' => 'Success',
            ],
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        try {
            $processor->process($callback);
            $this->fail(
                'Expected processing to fail when the payment attempt is missing.'
            );
        } catch (ModelNotFoundException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        $callback->refresh();

        $this->assertFalse($callback->processed);
        $this->assertNull($callback->processed_at);
        $this->assertNotEmpty($callback->processing_error);
    }

    public function test_two_cancellation_callbacks_for_same_attempt_do_not_duplicate_cancelled_transactions(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_FAILURE_123',
            'amount_minor' => 400000,
            'status' => PaymentAttemptStatus::Processing,
        ]);

        $callbackData = [
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_DUPLICATE_FAILURE_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
        ];

        $firstCallback = PaymentCallback::factory()->create($callbackData);
        $secondCallback = PaymentCallback::factory()->create($callbackData);

        $processor = app(
            PaymentCallbackProcessor::class
        );

        $processor->process($firstCallback);
        $processor->process($secondCallback);

        $this->assertDatabaseCount('payment_transactions', 1);

        $this->assertDatabaseHas('payment_transactions', [
            'payment_attempt_id' => $attempt->id,
            'type' => 'cancelled',
        ]);

        $secondCallback->refresh();

        $this->assertTrue($secondCallback->processed);
        $this->assertNotNull($secondCallback->processed_at);
        $this->assertNull($secondCallback->processing_error);
    }

    #[DataProvider('malformedResultCodes')]
    public function test_malformed_result_code_cannot_mark_payment_as_paid(
        mixed $resultCode
    ): void {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
            'paid_at' => null,
        ]);

        $order = $payment->order;

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_INVALID_RESULT_123',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Processing,
            'completed_at' => null,
        ]);

        // Simulate a malformed provider callback.
        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_INVALID_RESULT_123',
            'event_type' => 'payment.completed',
            'payload' => [
                'result_code' => $resultCode,
                'result_description' => 'Malformed result code',
            ],
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        $processor = app(PaymentCallbackProcessor::class);

        $processor->process($callback);

        $payment->refresh();
        $attempt->refresh();
        $order->refresh();
        $callback->refresh();

        // The payment must not be marked as paid.
        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        // The attempt must remain unresolved.
        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->status
        );

        $this->assertNull($attempt->completed_at);

        // The order must remain unpaid.
        $this->assertSame(
            'pending',
            $order->payment_status
        );

        // No financial transaction should be created.
        $this->assertDatabaseCount('payment_transactions', 0);

        // The malformed callback must remain diagnosable.
        $this->assertFalse($callback->processed);
        $this->assertNull($callback->processed_at);
        $this->assertNotEmpty($callback->processing_error);
    }

    public function test_unknown_result_code_keeps_payment_attempt_unresolved(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
            'paid_at' => null,
        ]);

        $order = $payment->order;

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_UNKNOWN_RESULT_123',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Processing,
            'completed_at' => null,
            'failure_code' => null,
            'failure_message' => null,
        ]);

        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_UNKNOWN_RESULT_123',
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 999999,
                'result_description' => 'Unknown provider result',
            ],
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        $processor = app(PaymentCallbackProcessor::class);

        $processor->process($callback);

        $payment->refresh();
        $attempt->refresh();
        $order->refresh();
        $callback->refresh();

        // The overall payment must remain unresolved.
        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        // The attempt must remain active.
        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->status
        );

        $this->assertNull($attempt->completed_at);
        $this->assertNull($attempt->failure_code);
        $this->assertNull($attempt->failure_message);

        // The order must remain unpaid.
        $this->assertSame(
            'pending',
            $order->payment_status
        );

        // No definitive financial outcome has been established.
        $this->assertDatabaseCount('payment_transactions', 0);

        // Preserve the callback for investigation.
        $this->assertFalse($callback->processed);
        $this->assertNull($callback->processed_at);
        $this->assertNotEmpty($callback->processing_error);
    }

    public function test_cancellation_callback_preserves_historical_failed_transaction(): void
    {
        $payment = Payment::factory()->create([
            'status' => PaymentStatus::Processing,
            'paid_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->create([
            'payment_id' => $payment->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'WS_CO_HISTORICAL_FAILURE_123',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Failed,
            'failure_code' => '1032',
            'failure_message' => 'Request cancelled by user.',
            'completed_at' => now()->subDay(),
        ]);

        // Simulate a transaction recorded before cancellation
        // classification was introduced.
        $transaction = PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Failed,
            'provider_reference' => $attempt->provider_reference,
            'amount_minor' => $attempt->amount_minor,
            'currency' => $payment->currency,
            'metadata' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
        ]);

        $originalCompletedAt = $attempt->completed_at->copy();

        // Simulate the provider sending the cancellation again.
        $callback = PaymentCallback::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => $attempt->provider_reference,
            'event_type' => 'payment.failed',
            'payload' => [
                'result_code' => 1032,
                'result_description' => 'Request cancelled by user.',
            ],
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        $processor = app(PaymentCallbackProcessor::class);

        $processor->process($callback);

        $attempt->refresh();
        $payment->refresh();
        $transaction->refresh();
        $callback->refresh();

        // Preserve the original transaction.
        $this->assertDatabaseCount('payment_transactions', 1);

        $this->assertSame(
            PaymentTransactionType::Failed,
            $transaction->type
        );

        // Do not create a new cancellation transaction.
        $this->assertDatabaseMissing('payment_transactions', [
            'payment_attempt_id' => $attempt->id,
            'type' => 'cancelled',
        ]);

        // Preserve the historical attempt.
        $this->assertSame(
            PaymentAttemptStatus::Failed,
            $attempt->status
        );

        $this->assertTrue(
            $originalCompletedAt->equalTo($attempt->completed_at)
        );

        $this->assertSame('1032', $attempt->failure_code);

        // The overall payment must remain unresolved.
        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        // The duplicate callback must be acknowledged.
        $this->assertTrue($callback->processed);
        $this->assertNotNull($callback->processed_at);
        $this->assertNull($callback->processing_error);
    }
}
