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
 * Validate the financial lifecycle and original submission
 * records before attempting automatic finalization.
 *
 * This service performs read-only checks. It does not
 * acquire locks, authenticate evidence or capture payments.
 *
 * The finalizer must repeat these checks against freshly
 * loaded and locked records before committing a capture.
 */
final class PaymentFinalizationEligibility
{
    public function assertEligible(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        CarbonImmutable $asOf
    ): void {
        // Verify that all records belong to the same
        // persisted financial lifecycle.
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

        // Only unresolved orders can enter the automatic
        // financial finalization path.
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

        // Restrict automatic finalization to the current
        // first-attempt payment architecture.
        if (
            $attempt->attempt_number !== 1
            || $attempt->status !== PaymentAttemptStatus::Processing
            || $attempt->started_at === null
            || $attempt->started_at->greaterThan($asOf)
            || $attempt->completed_at !== null
        ) {
            throw new DomainException(
                'Payment attempt is not eligible for automatic finalization.'
            );
        }

        // Conflicting historical evidence requires review.
        // Never silently overwrite existing failure or
        // definitive non-payment records.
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

        // All internal financial expectations must agree.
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

        // Other attempts are not yet supported by the
        // automatic finalization policy.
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
            $attempt
        );
    }

    /**
     * Require the original reserved request and provider
     * acceptance records to remain consistent.
     *
     * Provider acceptance is not proof of payment.
     */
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

    /**
     * Require the two events established by the current
     * first-attempt initiation service.
     */
    private function assertTransactionHistory(
        Payment $payment,
        PaymentAttempt $attempt
    ): void {
        // A transaction must never associate this attempt
        // with a different payment.
        if (
            $attempt->transactions()
                ->where('payment_id', '<>', $payment->id)
                ->exists()
        ) {
            throw new DomainException(
                'Payment attempt has conflicting transaction associations.'
            );
        }

        // Retrieve at most three rows because anything
        // beyond the two expected events requires review.
        $history = $payment->transactions()
            ->limit(3)
            ->get();

        if ($history->count() !== 2) {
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
