<?php

namespace App\Services\Payments\Mpesa;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use Illuminate\Support\Facades\DB;
use LogicException;

class MpesaCallbackVerificationService
{
    public function __construct(
        private readonly MpesaProvider $provider
    ) {}

    public function verify(PaymentCallback $callback): void
    {
        // Never hold database locks while querying Daraja.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException(
                'Callback verification cannot run inside a database transaction.'
            );
        }

        // Correlate the callback with an accepted attempt.
        $snapshot = DB::transaction(
            function () use ($callback): ?array {
                $context = $this->loadContext($callback->id);

                if ($context === null) {
                    return null;
                }

                [
                    $lockedCallback,
                    $order,
                    $payment,
                    $attempt,
                ] = $context;

                // Associate the callback with its internal records.
                $lockedCallback->update([
                    'payment_id' => $payment->id,
                    'payment_attempt_id' => $attempt->id,
                ]);

                return $this->snapshot($context);
            }
        );

        // An unmatched or ineligible callback remains unresolved.
        if ($snapshot === null) {
            return;
        }

        // Independently query Safaricom outside the transaction.
        $result = $this->provider->verifyPayment(
            $snapshot['provider_reference']
        );

        // Reject evidence belonging to another transaction.
        if (
            $result->provider !== PaymentProvider::Mpesa
            || $result->providerReference
            !== $snapshot['provider_reference']
        ) {
            return;
        }

        // Persist the observation only if the original records
        // remain consistent after the external request.
        DB::transaction(function () use (
            $callback,
            $snapshot,
            $result
        ): void {
            $context = $this->loadContext($callback->id);

            if ($context === null) {
                return;
            }

            if ($this->snapshot($context) !== $snapshot) {
                return;
            }

            [
                $lockedCallback,
                $order,
                $payment,
                $attempt,
            ] = $context;

            // Reject invalid verification timestamps.
            if (
                $result->queriedAt->lessThan($attempt->started_at)
                || $result->queriedAt->isFuture()
            ) {
                return;
            }

            // Retain a minimal observation of the provider query.
            // This is not authorization to capture a payment.
            $payload = $lockedCallback->payload;

            $payload['stk_query_observation'] = [
                'provider' => $result->provider->value,
                'provider_reference' => $result->providerReference,
                'status' => $result->status->value,
                'result_code' => $result->resultCode,
                'queried_at' => $result->queriedAt->toIso8601String(),
            ];

            $lockedCallback->update([
                'payload' => $payload,
            ]);

            // Deliberately do not:
            // - Mark the callback as processed.
            // - Change the payment attempt status.
            // - Mark the payment or order as paid.
            // - Create a captured transaction.
        });
    }

    /**
     * Load and validate the callback and its financial records.
     *
     * @return array{PaymentCallback, Order, Payment, PaymentAttempt}|null
     */
    private function loadContext(int $callbackId): ?array
    {
        // Lock the callback first.
        $callback = PaymentCallback::query()
            ->lockForUpdate()
            ->findOrFail($callbackId);

        if (
            $callback->processed
            || $callback->provider !== PaymentProvider::Mpesa
            || $callback->event_type !== 'mpesa.stk.unverified'
        ) {
            return null;
        }

        $checkoutReference = $callback->provider_reference;

        $merchantReference =
            $callback->payload['merchant_request_id'] ?? null;

        if (
            ! $this->validReference($checkoutReference)
            || ! $this->validReference($merchantReference)
            || ($callback->payload['checkout_request_id'] ?? null)
            !== $checkoutReference
        ) {
            return null;
        }

        // Identify the attempt without acquiring business locks
        // in the wrong order.
        $attempt = PaymentAttempt::query()
            ->where('provider', PaymentProvider::Mpesa->value)
            ->where('provider_reference', $checkoutReference)
            ->first();

        // Early callbacks remain available for later correlation.
        if ($attempt === null) {
            return null;
        }

        $payment = Payment::query()->find($attempt->payment_id);

        if ($payment === null) {
            return null;
        }

        // Acquire business locks in our established order:
        // Order -> Payment -> PaymentAttempt.
        $order = Order::query()
            ->lockForUpdate()
            ->find($payment->order_id);

        if ($order === null) {
            return null;
        }

        $payment = $order->payment()
            ->whereKey($payment->id)
            ->lockForUpdate()
            ->first();

        if ($payment === null) {
            return null;
        }

        $attempt = $payment->attempts()
            ->whereKey($attempt->id)
            ->lockForUpdate()
            ->first();

        if ($attempt === null) {
            return null;
        }

        // Revalidate provider, reference and lifecycle.
        if (
            $attempt->provider !== PaymentProvider::Mpesa
            || $attempt->provider_reference !== $checkoutReference
            || $attempt->status !== PaymentAttemptStatus::Processing
            || $attempt->started_at === null
            || $attempt->completed_at !== null
        ) {
            return null;
        }

        // Do not overwrite an existing conflicting association.
        if (
            (
                $callback->payment_id !== null
                && $callback->payment_id !== $payment->id
            )
            || (
                $callback->payment_attempt_id !== null
                && $callback->payment_attempt_id !== $attempt->id
            )
        ) {
            return null;
        }

        // Match both identifiers against the original
        // STK Push acceptance response.
        $response = $attempt->response_payload;

        if (
            ! is_array($response)
            || ($response['ResponseCode'] ?? null) !== '0'
            || ($response['CheckoutRequestID'] ?? null)
            !== $checkoutReference
            || ($response['MerchantRequestID'] ?? null)
            !== $merchantReference
        ) {
            return null;
        }

        // Validate the current merchant context against
        // the original request snapshot.
        $request = $attempt->request_payload;

        $shortcode = config('services.mpesa.shortcode');

        if (is_int($shortcode)) {
            $shortcode = (string) $shortcode;
        }

        if (
            config('services.mpesa.environment') !== 'sandbox'
            || ! is_string($shortcode)
            || preg_match('/\A[0-9]{1,12}\z/', $shortcode) !== 1
            || trim($shortcode, '0') === ''
            || ! is_array($request)
            || ($request['environment'] ?? null) !== 'sandbox'
            || ($request['BusinessShortCode'] ?? null)
            !== $shortcode
        ) {
            return null;
        }

        // Initially verify only unresolved M-Pesa payments.
        if (
            $order->status !== 'pending'
            || $order->payment_status !== 'pending'
            || $payment->status !== PaymentStatus::Processing
            || $payment->paid_at !== null
            || $payment->provider !== PaymentProvider::Mpesa
            || $payment->method !== PaymentMethod::Mpesa
        ) {
            return null;
        }

        // Verify consistency of our internal financial records.
        if (
            $order->currency !== 'KES'
            || $payment->currency !== 'KES'
            || $attempt->amount_minor <= 0
            || $attempt->amount_minor % 100 !== 0
            || $attempt->amount_minor !== $payment->amount_minor
            || $payment->amount_minor !== $order->total_minor
            || ($request['Amount'] ?? null)
            !== intdiv($attempt->amount_minor, 100)
        ) {
            return null;
        }

        // An existing capture must not be handled through
        // the unresolved-payment verification path.
        if (
            $payment->transactions()
                ->where('type', PaymentTransactionType::Captured->value)
                ->exists()
        ) {
            return null;
        }

        return [$callback, $order, $payment, $attempt];
    }

    /**
     * Capture the relevant state before the external query.
     */
    private function snapshot(array $context): array
    {
        [$callback, $order, $payment, $attempt] = $context;

        return [
            'callback_id' => $callback->id,
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'attempt_id' => $attempt->id,
            'provider_reference' => $attempt->provider_reference,
            'amount_minor' => $attempt->amount_minor,
            'started_at' => $attempt->started_at->toISOString(),
            'callback_payload' => $callback->payload,
            'request_payload' => $attempt->request_payload,
            'response_payload' => $attempt->response_payload,
        ];
    }

    private function validReference(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[A-Za-z0-9_-]{1,150}\z/', $value) === 1;
    }
}
