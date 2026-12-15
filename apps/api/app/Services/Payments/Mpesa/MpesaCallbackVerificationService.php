<?php

namespace App\Services\Payments\Mpesa;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCallback;
use App\Services\Payments\DTOs\PaymentVerificationResult;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

class MpesaCallbackVerificationService
{
    public function __construct(
        private readonly MpesaProvider $provider
    ) {}

    /**
     * Correlate and independently verify a saved callback.
     */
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

            // Prevent stale evidence from being saved against
            // records that changed during the provider request.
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
            $payload = $lockedCallback->payload;

            $payload['stk_query_observation'] = [
                'provider' => $result->provider->value,
                'provider_reference' => $result->providerReference,
                'status' => $result->status->value,
                'result_code' => $result->resultCode,
                'queried_at' => $result->queriedAt->toIso8601String(),
            ];

            // Assess the available financial evidence.
            $payload['financial_assessment'] =
                $this->assessFinancialEvidence(
                    $lockedCallback,
                    $attempt,
                    $result
                );

            // Persist both the query observation and assessment.
            $lockedCallback->update([
                'payload' => $payload,
            ]);

            // Deliberately do not:
            // - Mark the callback as processed.
            // - Change the payment attempt status.
            // - Mark the payment or order as paid.
            // - Create a captured transaction.
            // - Authorize another payment attempt.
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

        // Only supported unresolved notifications may proceed.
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

        // Validate both provider identifiers.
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

        $partyB = config('services.mpesa.party_b');

        $transactionType = config(
            'services.mpesa.transaction_type'
        );

        // Normalize configured shortcode values.
        if (is_int($shortcode)) {
            $shortcode = (string) $shortcode;
        }

        if (is_int($partyB)) {
            $partyB = (string) $partyB;
        }

        // Require the original environment and merchant configuration.
        if (
            config('services.mpesa.environment') !== 'sandbox'
            || ! $this->validShortcode($shortcode)
            || ! $this->validShortcode($partyB)
            || ! in_array(
                $transactionType,
                [
                    'CustomerPayBillOnline',
                    'CustomerBuyGoodsOnline',
                ],
                true
            )
            || ! is_array($request)
            || ($request['environment'] ?? null) !== 'sandbox'
            || ($request['BusinessShortCode'] ?? null)
            !== $shortcode
            || ($request['PartyB'] ?? null) !== $partyB
            || ($request['TransactionType'] ?? null)
            !== $transactionType
        ) {
            return null;
        }

        // PayBill submissions must retain their original
        // shortcode and receiving party relationship.
        if (
            $transactionType === 'CustomerPayBillOnline'
            && $shortcode !== $partyB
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
            'callback_payment_id' => $callback->payment_id,
            'callback_attempt_id' => $callback->payment_attempt_id,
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

    /**
     * Validate provider-generated request identifiers.
     */
    private function validReference(mixed $value): bool
    {
        return is_string($value)
            && preg_match(
                '/\A[A-Za-z0-9_-]{1,150}\z/',
                $value
            ) === 1;
    }

    /**
     * Validate a configured merchant shortcode.
     */
    private function validShortcode(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9]{1,12}\z/', $value) === 1
            && trim($value, '0') !== '';
    }

    /**
     * Assess financial consistency without authorizing capture.
     */
    private function assessFinancialEvidence(
        PaymentCallback $callback,
        PaymentAttempt $attempt,
        PaymentVerificationResult $result
    ): array {
        $payload = $callback->payload;

        $request = $attempt->request_payload;

        $issues = [];

        $callbackCode = $payload['result_code'] ?? null;

        $callbackSucceeded = $callbackCode === '0';

        // Require a canonical callback result code.
        if (
            ! is_string($callbackCode)
            || preg_match(
                '/\A(?:0|[1-9][0-9]{0,9})\z/',
                $callbackCode
            ) !== 1
        ) {
            $issues[] = 'invalid_callback_result_code';
        }

        // Detect conflicting callback and query outcomes.
        if (
            $result->resultCode !== null
            && $callbackCode !== $result->resultCode
        ) {
            $issues[] = 'conflicting_result_codes';
        }

        // A Paid enum alone must not establish query success.
        $querySucceeded =
            $result->status === PaymentVerificationStatus::Paid
            && $result->resultCode === '0'
            && ($result->payload['CheckoutRequestID'] ?? null)
            === $attempt->provider_reference
            && ($result->payload['ResponseCode'] ?? null) === '0'
            && ($result->payload['ResultCode'] ?? null) === '0';

        if (
            $result->status === PaymentVerificationStatus::Paid
            && ! $querySucceeded
        ) {
            $issues[] = 'inconsistent_query_evidence';
        }

        // Compare the reported amount with the original amount.
        $reportedAmount = $payload['amount_minor'] ?? null;

        if ($reportedAmount === null) {
            // Unsuccessful callbacks may omit financial metadata.
            if ($callbackSucceeded) {
                $issues[] = 'missing_callback_amount';
            }
        } elseif (
            ! is_int($reportedAmount)
            || $reportedAmount !== $attempt->amount_minor
        ) {
            $issues[] = 'amount_mismatch';
        }

        // Validate receipt structure, not receipt authenticity.
        $receipt = $payload['receipt_number'] ?? null;

        if ($receipt === null) {
            if ($callbackSucceeded) {
                $issues[] = 'missing_receipt_number';
            }
        } elseif (
            ! is_string($receipt)
            || preg_match(
                '/\A[A-Za-z0-9]{1,64}\z/',
                $receipt
            ) !== 1
        ) {
            $issues[] = 'invalid_receipt_number';
        }

        // Compare the reported phone suffix against
        // the original submission evidence.
        $expectedPhone = $request['phone_last_four'] ?? null;

        $reportedPhone = $payload['phone_last_four'] ?? null;

        if (
            ! is_string($expectedPhone)
            || preg_match(
                '/\A[0-9]{4}\z/',
                $expectedPhone
            ) !== 1
        ) {
            $issues[] = 'invalid_original_phone_evidence';
        }

        if ($reportedPhone === null) {
            if ($callbackSucceeded) {
                $issues[] = 'missing_callback_phone';
            }
        } elseif ($reportedPhone !== $expectedPhone) {
            $issues[] = 'phone_mismatch';
        }

        // Validate the reported timestamp format and calendar date.
        $transactionDate = $payload['transaction_date'] ?? null;

        if ($transactionDate === null) {
            if ($callbackSucceeded) {
                $issues[] = 'missing_transaction_date';
            }
        } elseif (! $this->validTransactionDate($transactionDate)) {
            $issues[] = 'invalid_transaction_date';
        }

        // Classify the available evidence conservatively.
        $status = match (true) {
            $issues !== [] => 'requires_review',

            $callbackSucceeded && $querySucceeded => 'awaiting_financial_evidence',

            default => 'unresolved',
        };

        // Neither a matching callback nor an STK Query result
        // independently establishes all financial details.
        return [
            'status' => $status,
            'expected_amount_minor' => $attempt->amount_minor,
            'reported_amount_minor' => $reportedAmount,
            'currency' => 'KES',
            'callback_reports_success' => $callbackSucceeded,
            'query_reports_success' => $querySucceeded,
            'issues' => $issues,
            'capture_authorized' => false,
            'assessed_at' => now('UTC')->toIso8601String(),
        ];
    }

    /**
     * Validate a reported transaction timestamp.
     *
     * The timestamp remains an unverified callback claim.
     */
    private function validTransactionDate(mixed $value): bool
    {
        if (
            ! is_string($value)
            || preg_match('/\A[0-9]{14}\z/', $value) !== 1
        ) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat(
            '!YmdHis',
            $value
        );

        return $date !== false
            && $date->format('YmdHis') === $value;
    }
}
