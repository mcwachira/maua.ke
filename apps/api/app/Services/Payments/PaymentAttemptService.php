<?php

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentAttemptService
{
    public function createAttempt(
        User $user,
        Payment $payment
    ): PaymentAttempt {
        return DB::transaction(function () use ($user, $payment) {

            // Identify the parent order using fresh database information.
            $payment = Payment::query()->findOrFail($payment->id);

            // Lock the order first.
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($payment->order_id);

            // Verify that the customer owns the order.
            if ($order->user_id !== $user->id) {
                throw new AuthorizationException(
                    'You are not authorized to pay for this order.'
                );
            }

            // Lock the payment second.
            $payment = $order->payment()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Verify order eligibility.
            if (
                $order->status !== 'pending'
                || $order->payment_status !== 'pending'
            ) {
                throw ValidationException::withMessages([
                    'order' => 'This order is not eligible for payment.',
                ]);
            }

            // Verify payment eligibility.
            if (
                $payment->status !== PaymentStatus::Pending
                || $payment->paid_at !== null
                || (
                    $payment->expires_at !== null
                    && $payment->expires_at->isPast()
                )
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'This payment is not eligible for a new attempt.',
                ]);
            }

            // Verify financial consistency.
            if (
                $payment->amount_minor <= 0
                || $payment->amount_minor !== $order->total_minor
                || $payment->currency !== $order->currency
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment amount or currency is invalid.',
                ]);
            }

            // Only M-Pesa payments in KES are currently supported.
            if (
                $payment->method !== PaymentMethod::Mpesa
                || $payment->provider !== PaymentProvider::Mpesa
                || $payment->currency !== 'KES'
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Unsupported payment configuration.',
                ]);
            }

            // Initially support first attempts only.
            // Retry eligibility will be implemented separately.
            if ($payment->attempts()->exists()) {
                throw ValidationException::withMessages([
                    'payment' => 'This payment already has an attempt.',
                ]);
            }

            // Create the first payment attempt.
            return $payment->attempts()->create([
                'attempt_number' => 1,
                'provider' => $payment->provider,
                'provider_reference' => null,
                'amount_minor' => $payment->amount_minor,
                'status' => PaymentAttemptStatus::Pending,
                'request_payload' => null,
                'response_payload' => null,
                'failure_code' => null,
                'failure_message' => null,
                'started_at' => null,
                'completed_at' => null,
            ]);
        });
    }
}
