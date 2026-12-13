<?php

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\DB;
use Throwable;

class PaymentCallbackProcessor
{
    /**
     * Process a saved callback from a payment provider.
     */
    public function process(PaymentCallback $callback): void
    {
        try {
            DB::transaction(function () use ($callback): void {
                // Lock the callback to prevent concurrent processing.
                $callback = PaymentCallback::query()
                    ->lockForUpdate()
                    ->findOrFail($callback->id);

                // Skip callbacks already handled successfully.
                if ($callback->processed) {
                    return;
                }

                // Prevent unverified M-Pesa notifications from triggering
                // financial changes before independent verification.
                if ($callback->event_type === 'mpesa.stk.unverified') {
                    return;
                }

                // Identify the matching payment attempt without locking it yet.
                $attempt = PaymentAttempt::query()
                    ->where('provider', $callback->provider->value)
                    ->where(
                        'provider_reference',
                        $callback->provider_reference
                    )
                    ->firstOrFail();

                // This processor currently handles M-Pesa callbacks only.
                if ($callback->provider->value !== 'mpesa') {
                    return;
                }

                // Extract the provider result code.
                $resultCode = $callback->payload['result_code'] ?? null;

                // Leave callbacks without a result code pending.
                if ($resultCode === null) {
                    return;
                }

                // Accept only non-negative integers or digit-only strings.
                if (
                    ! (is_int($resultCode) && $resultCode >= 0)
                    && ! (
                        is_string($resultCode)
                        && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $resultCode) === 1
                    )
                ) {
                    $callback->update([
                        'processing_error' => 'Invalid M-Pesa result code.',
                    ]);

                    return;
                }

                // Identify the parent payment before acquiring business record locks.
                $payment = Payment::query()
                    ->findOrFail($attempt->payment_id);

                // Lock the order first.
                $order = Order::query()
                    ->lockForUpdate()
                    ->findOrFail($payment->order_id);

                // Lock the payment second and verify its relationship.
                $payment = $order->payment()
                    ->whereKey($payment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Lock the payment attempt last and revalidate its identity.
                $attempt = $payment->attempts()
                    ->whereKey($attempt->id)
                    ->where('provider', $callback->provider->value)
                    ->where('provider_reference', $callback->provider_reference)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Prevent duplicate captures for an already captured attempt.
                $alreadyCaptured = PaymentTransaction::query()
                    ->where('payment_attempt_id', $attempt->id)
                    ->where('type', PaymentTransactionType::Captured)
                    ->exists();

                if ($alreadyCaptured) {
                    $callback->update([
                        'processed' => true,
                        'processed_at' => now(),
                        'processing_error' => null,
                    ]);

                    return;
                }

                $successful = $resultCode === 0 || $resultCode === '0';

                // Recognize only explicitly supported failure result codes.
                $isCancellation = in_array(
                    $resultCode,
                    [1032, '1032'],
                    true
                );

                // Keep uncertain payment outcomes unresolved.
                if (! $successful && ! $isCancellation) {
                    $callback->update([
                        'processing_error' => 'Unrecognized M-Pesa result code: '
                            .$resultCode,
                    ]);

                    return;
                }

                // Prevent duplicate cancellation transactions and preserve
                // compatibility with historical failed transactions.
                if (! $successful) {
                    $alreadyRecorded = PaymentTransaction::query()
                        ->where('payment_attempt_id', $attempt->id)
                        ->whereIn('type', [
                            PaymentTransactionType::Failed->value,
                            PaymentTransactionType::Cancelled->value,
                        ])
                        ->exists();

                    if ($alreadyRecorded) {
                        $callback->update([
                            'processed' => true,
                            'processed_at' => now(),
                            'processing_error' => null,
                        ]);

                        return;
                    }
                }

                if ($successful) {
                    $attempt->update([
                        'status' => PaymentAttemptStatus::Succeeded,
                        'completed_at' => now(),
                    ]);

                    $payment->update([
                        'status' => PaymentStatus::Paid,
                        'paid_at' => now(),
                    ]);
                    $order->update([
                        'payment_status' => 'paid',
                    ]);

                    PaymentTransaction::create([
                        'payment_id' => $payment->id,
                        'payment_attempt_id' => $attempt->id,
                        'type' => PaymentTransactionType::Captured,
                        'provider_reference' => $callback->provider_reference,
                        'amount_minor' => $attempt->amount_minor,
                        'currency' => $payment->currency,
                        'metadata' => [
                            'callback_id' => $callback->id,
                            'event_type' => $callback->event_type,
                            'result_code' => $resultCode,
                        ],
                    ]);
                } else {

                    $attempt->update([
                        'status' => PaymentAttemptStatus::Cancelled,
                        'completed_at' => now(),
                        'failure_code' => (string) $resultCode,
                        'failure_message' => $callback->payload[
                            'result_description'
                            ] ?? 'The payment provider reported a cancellation.',
                    ]);

                    PaymentTransaction::create([
                        'payment_id' => $payment->id,
                        'payment_attempt_id' => $attempt->id,
                        'type' => PaymentTransactionType::Cancelled,
                        'provider_reference' => $callback->provider_reference,
                        'amount_minor' => $attempt->amount_minor,
                        'currency' => $payment->currency,
                        'metadata' => [
                            'callback_id' => $callback->id,
                            'event_type' => $callback->event_type,
                            'result_code' => $resultCode,
                            'result_description' => $callback->payload[
                                'result_description'
                                ] ?? null,
                        ],
                    ]);
                }

                // Complete the callback only after all changes succeed.
                $callback->update([
                    'processed' => true,
                    'processed_at' => now(),
                    'processing_error' => null,
                ]);
            });
        } catch (Throwable $exception) {
            // The transaction has rolled back before we reach this point.
            // Store the error separately so failed callbacks remain diagnosable.
            try {
                PaymentCallback::query()
                    ->whereKey($callback->id)
                    ->where('processed', false)
                    ->update([
                        'processing_error' => mb_substr(
                            get_class($exception).': '.$exception->getMessage(),
                            0,
                            4000
                        ),
                    ]);
            } catch (Throwable) {
                // Do not let an error-recording failure hide the original error.
            }

            // Preserve the original exception so callers can retry or alert.
            throw $exception;
        }
    }
}
