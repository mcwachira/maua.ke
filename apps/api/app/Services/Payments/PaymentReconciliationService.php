<?php

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use Illuminate\Support\Facades\DB;

class PaymentReconciliationService
{
    public function __construct(
        private readonly PaymentProviderInterface $provider
    ) {}

    public function reconcile(PaymentAttempt $attempt): void
    {
        // Retrieve the current attempt from the database.
        $attempt = PaymentAttempt::query()->findOrFail($attempt->id);

        // Only M-Pesa reconciliation is currently supported.
        if ($attempt->provider !== PaymentProvider::Mpesa) {
            return;
        }

        // The configured provider must match the attempt.
        if ($this->provider->provider() !== $attempt->provider) {
            return;
        }

        // A provider reference is required for reconciliation.
        if (
            $attempt->provider_reference === null
            || trim($attempt->provider_reference) === ''
        ) {
            return;
        }

        // Initially reconcile reported cancellations only.
        if ($attempt->status !== PaymentAttemptStatus::Cancelled) {
            return;
        }

        // Query the provider outside the database transaction.
        $result = $this->provider->verifyPayment(
            $attempt->provider_reference
        );

        // Verify that the response belongs to this provider.
        if ($result->provider !== $attempt->provider) {
            return;
        }

        // Verify that the response belongs to this attempt.
        if ($result->providerReference !== $attempt->provider_reference) {
            return;
        }

        // Only definitive non-payment can produce verification evidence.
        if ($result->status !== PaymentVerificationStatus::NotPaid) {
            return;
        }

        DB::transaction(function () use ($attempt, $result): void {
            // Identify the parent payment.
            $payment = Payment::query()
                ->findOrFail($attempt->payment_id);

            // Lock the order first.
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($payment->order_id);

            // Lock the payment second.
            $payment = $order->payment()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Lock the payment attempt third.
            $lockedAttempt = $payment->attempts()
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revalidate the attempt after the provider request.
            if (
                $lockedAttempt->provider !== $result->provider
                || $lockedAttempt->provider_reference !== $result->providerReference
                || $lockedAttempt->status !== PaymentAttemptStatus::Cancelled
            ) {
                return;
            }

            // Preserve evidence if reconciliation already succeeded.
            if ($lockedAttempt->non_payment_verified_at !== null) {
                return;
            }

            // Verify that the parent payment remains unresolved.
            if (
                $payment->status !== PaymentStatus::Processing
                || $payment->paid_at !== null
                || $order->payment_status !== 'pending'
            ) {
                return;
            }

            // Ensure all financial amounts remain consistent.
            if (
                $order->total_minor <= 0
                || $payment->amount_minor <= 0
                || $lockedAttempt->amount_minor <= 0
                || $payment->amount_minor !== $order->total_minor
                || $lockedAttempt->amount_minor !== $payment->amount_minor
            ) {
                return;
            }

            // Ensure the currency is consistent and supported.
            if (
                $payment->currency !== $order->currency
                || $payment->currency !== 'KES'
            ) {
                return;
            }

            // Never record non-payment evidence against
            // a payment that already has a captured transaction.
            if (
                $payment->transactions()
                    ->where('type', PaymentTransactionType::Captured->value)
                    ->exists()
            ) {
                return;
            }

            // Ensure the attempt has a complete lifecycle.
            if (
                $lockedAttempt->started_at === null
                || $lockedAttempt->completed_at === null
            ) {
                return;
            }

            // Ensure the attempt timestamps are chronological.
            if (
                $lockedAttempt->completed_at->lessThan(
                    $lockedAttempt->started_at
                )
            ) {
                return;
            }

            // Ensure verification occurred after attempt completion
            // and is not dated in the future.
            if (
                $result->queriedAt->lessThan($lockedAttempt->completed_at)
                || $result->queriedAt->isFuture()
            ) {
                return;
            }

            // Persist the verification evidence explicitly.
            $lockedAttempt->non_payment_verified_at = $result->queriedAt;

            $lockedAttempt->non_payment_verification_source = 'mpesa_stk_query';

            $lockedAttempt->non_payment_verification_payload = $result->payload;

            $lockedAttempt->save();
        });
    }
}
