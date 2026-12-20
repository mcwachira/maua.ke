<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Read-only financial lifecycle validation for new and
 * previously completed financial finalizations.
 *
 * The caller must acquire the appropriate financial locks.
 */
final class PaymentFinalizationEligibility
{
    public function assertEligible(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        CarbonImmutable $asOf
    ): void {
        $this->assertLifecycle(
            $order,
            $payment,
            $attempt,
            $asOf,
            false
        );
    }

    public function assertFinalized(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        CarbonImmutable $asOf
    ): void {
        $this->assertLifecycle(
            $order,
            $payment,
            $attempt,
            $asOf,
            true
        );
    }

    private function assertLifecycle(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        CarbonImmutable $asOf,
        bool $finalized
    ): void {
        if (
            ! $order->exists
            || ! $payment->exists
            || ! $attempt->exists
            || $payment->order_id !== $order->id
            || $attempt->payment_id !== $payment->id
        ) {
            throw new DomainException(
                'Inconsistent payment record relationships.'
            );
        }

        if ($finalized) {
            // Fulfillment may legitimately progress after
            // successful financial finalization.
            if (
                $order->payment_status !== 'paid'
                || $payment->status !== PaymentStatus::Paid
                || $payment->paid_at === null
                || $payment->paid_at->greaterThan($asOf)
                || $attempt->status !== PaymentAttemptStatus::Succeeded
                || $attempt->completed_at === null
                || $attempt->completed_at->greaterThan($asOf)
            ) {
                throw new DomainException(
                    'Completed financial lifecycle is inconsistent.'
                );
            }
        } else {
            if (
                $order->status !== 'pending'
                || $order->payment_status !== 'pending'
            ) {
                throw new DomainException(
                    'Order is not eligible for automatic finalization.'
                );
            }

            if (
                $payment->status !== PaymentStatus::Processing
                || $payment->paid_at !== null
                || (
                    $payment->expires_at !== null
                    && $payment->expires_at->lessThanOrEqualTo($asOf)
                )
            ) {
                throw new DomainException(
                    'Payment is not eligible for automatic finalization.'
                );
            }

            if (
                $attempt->status !== PaymentAttemptStatus::Processing
                || $attempt->completed_at !== null
            ) {
                throw new DomainException(
                    'Payment attempt is not eligible for automatic finalization.'
                );
            }
        }

        // Both paths currently support first attempts only.
        if (
            $attempt->attempt_number !== 1
            || $attempt->started_at === null
            || $attempt->started_at->greaterThan($asOf)
        ) {
            throw new DomainException(
                'Payment attempt lifecycle is inconsistent.'
            );
        }

        if (
            $finalized
            && (
                $attempt->completed_at->lessThan($attempt->started_at)
                || $payment->paid_at->lessThan($attempt->started_at)
                || $payment->paid_at->greaterThan($attempt->completed_at)
            )
        ) {
            throw new DomainException(
                'Completed financial timestamps are inconsistent.'
            );
        }

        // Never silently overwrite or ignore conflicting
        // failure and definitive non-payment evidence.
        if (
            $attempt->failure_code !== null
            || $attempt->failure_message !== null
            || $attempt->non_payment_verified_at !== null
            || $attempt->non_payment_verification_source !== null
            || $attempt->non_payment_verification_payload !== null
        ) {
            throw new DomainException(
                'Payment attempt contains conflicting historical evidence.'
            );
        }

        if (
            $order->total_minor <= 0
            || $payment->amount_minor !== $order->total_minor
            || $attempt->amount_minor !== $payment->amount_minor
            || $order->currency !== $payment->currency
            || $payment->currency !== 'KES'
            || $attempt->amount_minor % 100 !== 0
        ) {
            throw new DomainException(
                'Payment financial expectations are inconsistent.'
            );
        }

        $this->assertAcceptedSubmission($attempt);

        if (
            $payment->attempts()
                ->where('id', '<>', $attempt->id)
                ->exists()
        ) {
            throw new DomainException(
                'Payment contains additional payment attempts.'
            );
        }

        $this->assertTransactionHistory(
            $payment,
            $attempt,
            $finalized
        );
    }

    private function assertAcceptedSubmission(
        PaymentAttempt $attempt
    ): void {
        $request = $attempt->request_payload;

        $response = $attempt->response_payload;

        $reference = $attempt->provider_reference;

        if (
            ! is_array($request)
            || ! is_array($response)
            || ! $this->validReference($reference)
            || ! $this->validReference(
                $response['MerchantRequestID'] ?? null
            )
            || ($response['CheckoutRequestID'] ?? null) !== $reference
            || ($response['ResponseCode'] ?? null) !== '0'
        ) {
            throw new DomainException(
                'Original provider acceptance evidence is missing or inconsistent.'
            );
        }

        if (
            ($request['Amount'] ?? null)
            !== intdiv($attempt->amount_minor, 100)
            || ($request['AccountReference'] ?? null)
            !== 'A'.$attempt->id
        ) {
            throw new DomainException(
                'Original payment submission is inconsistent.'
            );
        }
    }

    private function assertTransactionHistory(
        Payment $payment,
        PaymentAttempt $attempt,
        bool $finalized
    ): void {
        if (
            $attempt->transactions()
                ->where('payment_id', '<>', $payment->id)
                ->exists()
        ) {
            throw new DomainException(
                'Payment attempt has conflicting transaction associations.'
            );
        }

        $expectedCount = $finalized ? 3 : 2;

        $history = $payment->transactions()
            ->limit($expectedCount + 1)
            ->get();

        if ($history->count() !== $expectedCount) {
            throw new DomainException(
                'Unexpected payment transaction history.'
            );
        }

        $initiated = $history->first(
            fn (PaymentTransaction $transaction): bool => $transaction->type === PaymentTransactionType::Initiated
        );

        $processing = $history->first(
            fn (PaymentTransaction $transaction): bool => $transaction->type === PaymentTransactionType::Processing
        );

        $captured = $history->first(
            fn (PaymentTransaction $transaction): bool => $transaction->type === PaymentTransactionType::Captured
        );

        if (
            $initiated === null
            || $processing === null
            || $initiated->provider_reference !== null
            || $processing->provider_reference !== $attempt->provider_reference
        ) {
            throw new DomainException(
                'Inconsistent payment submission transaction history.'
            );
        }

        if ($finalized) {
            if (
                $captured === null
                || $captured->provider_reference !== $attempt->provider_reference
                || ! is_array($captured->metadata)
                || ($captured->metadata['stage'] ?? null)
                    !== 'financial_evidence_verified'
            ) {
                throw new DomainException(
                    'Recorded capture transaction is inconsistent.'
                );
            }
        } elseif ($captured !== null) {
            throw new DomainException(
                'Payment already contains a captured transaction.'
            );
        }

        foreach ($history as $transaction) {
            if (
                $transaction->payment_attempt_id !== $attempt->id
                || $transaction->amount_minor !== $payment->amount_minor
                || $transaction->currency !== $payment->currency
            ) {
                throw new DomainException(
                    'Payment transaction financial expectations are inconsistent.'
                );
            }
        }
    }

    private function validReference(mixed $value): bool
    {
        return is_string($value)
            && preg_match(
                '/\A[A-Za-z0-9._:-]{1,150}\z/',
                $value
            ) === 1;
    }
}
