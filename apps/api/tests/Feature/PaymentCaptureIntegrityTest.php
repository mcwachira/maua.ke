<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentCaptureIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a synthetic historical payment attempt.
     */
    private function createAttempt(
        Payment $payment,
        int $attemptNumber = 1
    ): PaymentAttempt {
        return PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => $attemptNumber,
                'provider' => $payment->provider,
                'amount_minor' => $payment->amount_minor,
                'status' => PaymentAttemptStatus::Succeeded,
                'started_at' => now()->subMinute(),
                'completed_at' => now(),
            ]);
    }

    /**
     * Insert a transaction directly to exercise
     * database-level integrity constraints.
     */
    private function recordTransaction(
        Payment $payment,
        ?PaymentAttempt $attempt,
        PaymentTransactionType $type
    ): PaymentTransaction {
        return PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt?->id,
            'type' => $type,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'provider_reference' => null,
        ]);
    }

    public function test_cannot_capture_the_same_attempt_twice(): void
    {
        $payment = Payment::factory()->create();

        $attempt = $this->createAttempt($payment);

        $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Captured
        );

        $this->expectException(QueryException::class);

        $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Captured
        );
    }

    public function test_cannot_capture_different_attempts_for_the_same_payment(): void
    {
        $payment = Payment::factory()->create();

        $firstAttempt = $this->createAttempt(
            $payment,
            1
        );

        $secondAttempt = $this->createAttempt(
            $payment,
            2
        );

        $this->recordTransaction(
            $payment,
            $firstAttempt,
            PaymentTransactionType::Captured
        );

        $this->expectException(QueryException::class);

        // The attempt is different, but the payment
        // has already been captured.
        $this->recordTransaction(
            $payment,
            $secondAttempt,
            PaymentTransactionType::Captured
        );
    }

    public function test_null_attempt_id_cannot_bypass_capture_uniqueness(): void
    {
        $payment = Payment::factory()->create();

        $attempt = $this->createAttempt($payment);

        $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Captured
        );

        $this->expectException(QueryException::class);

        // The payment-level restriction must still apply
        // when no attempt ID is supplied.
        $this->recordTransaction(
            $payment,
            null,
            PaymentTransactionType::Captured
        );
    }

    public function test_different_payments_can_each_have_a_capture(): void
    {
        $firstPayment = Payment::factory()->create();

        $secondPayment = Payment::factory()->create();

        $firstAttempt = $this->createAttempt(
            $firstPayment
        );

        $secondAttempt = $this->createAttempt(
            $secondPayment
        );

        $this->recordTransaction(
            $firstPayment,
            $firstAttempt,
            PaymentTransactionType::Captured
        );

        $this->recordTransaction(
            $secondPayment,
            $secondAttempt,
            PaymentTransactionType::Captured
        );

        $this->assertSame(
            2,
            PaymentTransaction::query()
                ->where(
                    'type',
                    PaymentTransactionType::Captured->value
                )
                ->count()
        );
    }

    public function test_multiple_non_capture_transactions_are_allowed(): void
    {
        $payment = Payment::factory()->create();

        $attempt = $this->createAttempt($payment);

        $types = [
            PaymentTransactionType::Initiated,
            PaymentTransactionType::Processing,
            PaymentTransactionType::Authorized,
            PaymentTransactionType::Failed,
            PaymentTransactionType::Cancelled,
            PaymentTransactionType::Refunded,
        ];

        foreach ($types as $type) {
            $this->recordTransaction(
                $payment,
                $attempt,
                $type
            );

            $this->recordTransaction(
                $payment,
                $attempt,
                $type
            );
        }

        $this->assertDatabaseCount(
            'payment_transactions',
            12
        );
    }

    public function test_capture_preserves_existing_transaction_history(): void
    {
        $payment = Payment::factory()->create();

        $attempt = $this->createAttempt($payment);

        $initiated = $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Initiated
        );

        $processing = $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Processing
        );

        $captured = $this->recordTransaction(
            $payment,
            $attempt,
            PaymentTransactionType::Captured
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            3
        );

        $this->assertSame(
            PaymentTransactionType::Initiated,
            $initiated->fresh()->type
        );

        $this->assertSame(
            PaymentTransactionType::Processing,
            $processing->fresh()->type
        );

        $this->assertSame(
            PaymentTransactionType::Captured,
            $captured->fresh()->type
        );

        $this->assertSame(
            $payment->amount_minor,
            $captured->fresh()->amount_minor
        );
    }
}
