<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Models\PaymentCallback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use stdClass;

class MpesaCallbackController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 16384;

    public function __invoke(
        Request $request,
        string $token
    ): JsonResponse {
        $configuredToken = config(
            'services.mpesa.callback_token'
        );

        // Keep callback reception restricted to sandbox.
        // Require an explicitly configured access token.
        if (
            config('services.mpesa.environment') !== 'sandbox'
            || ! is_string($configuredToken)
            || preg_match(
                '/\A[a-f0-9]{64}\z/',
                $configuredToken
            ) !== 1
            || ! hash_equals($configuredToken, $token)
        ) {
            return response()->json([
                'message' => 'Not found.',
            ], 404);
        }

        // Only accept JSON notifications.
        if (! $request->isJson()) {
            return response()->json([
                'message' => 'Unsupported content type.',
            ], 415);
        }

        $rawBody = $request->getContent();

        // Limit the size of callback payloads.
        if (strlen($rawBody) > self::MAX_PAYLOAD_BYTES) {
            return response()->json([
                'message' => 'Callback payload is too large.',
            ], 413);
        }

        // Parse the original JSON without relying on
        // Laravel's input transformation middleware.
        try {
            $body = json_decode(
                $rawBody,
                false,
                16,
                JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING
            );
        } catch (JsonException) {
            return response()->json([
                'message' => 'Invalid callback JSON.',
            ], 400);
        }

        // Validate and normalize only supported fields.
        try {
            $payload = $this->normalizePayload($body);
        } catch (InvalidArgumentException) {
            return response()->json([
                'message' => 'Invalid M-Pesa callback payload.',
            ], 422);
        }

        // Persist the notification before acknowledging it.
        //
        // Do not associate it with a payment yet.
        // Do not invoke the existing callback processor.
        // Do not trust its financial claims.
        PaymentCallback::create([
            'payment_id' => null,
            'payment_attempt_id' => null,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => $payload['checkout_request_id'],
            'event_type' => 'mpesa.stk.unverified',
            'payload' => $payload,
            'headers' => null,
            'processed' => false,
            'processed_at' => null,
            'processing_error' => null,
        ]);

        // Acknowledge receipt, not successful payment.
        return response()->json([
            'ResultCode' => 0,
            'ResultDesc' => 'Accepted',
        ]);
    }

    /**
     * Normalize the supported M-Pesa callback fields.
     */
    private function normalizePayload(mixed $body): array
    {
        if (
            ! $body instanceof stdClass
            || ! ($body->Body ?? null) instanceof stdClass
            || ! ($body->Body->stkCallback ?? null) instanceof stdClass
        ) {
            throw new InvalidArgumentException(
                'Invalid callback structure.'
            );
        }

        $callback = $body->Body->stkCallback;

        $merchantRequestId = $this->validateReference(
            $callback->MerchantRequestID ?? null
        );

        $checkoutRequestId = $this->validateReference(
            $callback->CheckoutRequestID ?? null
        );

        $resultCode = $this->normalizeResultCode(
            $callback->ResultCode ?? null
        );

        $payload = [
            'merchant_request_id' => $merchantRequestId,
            'checkout_request_id' => $checkoutRequestId,
            'result_code' => $resultCode,
            'amount_minor' => null,
            'receipt_number' => null,
            'transaction_date' => null,
            'phone_last_four' => null,
        ];

        $metadata = $callback->CallbackMetadata ?? null;

        // Unsuccessful callbacks may not contain metadata.
        // Incomplete success notifications remain unverified.
        if ($metadata === null) {
            return $payload;
        }

        if (
            ! $metadata instanceof stdClass
            || ! is_array($metadata->Item ?? null)
            || count($metadata->Item) > 32
        ) {
            throw new InvalidArgumentException(
                'Invalid callback metadata.'
            );
        }

        $supportedFields = [
            'Amount',
            'MpesaReceiptNumber',
            'TransactionDate',
            'PhoneNumber',
        ];

        $seenFields = [];

        foreach ($metadata->Item as $item) {
            if (
                ! $item instanceof stdClass
                || ! is_string($item->Name ?? null)
            ) {
                throw new InvalidArgumentException(
                    'Invalid callback metadata item.'
                );
            }

            $name = $item->Name;

            // Ignore unsupported metadata, including Balance.
            if (! in_array($name, $supportedFields, true)) {
                continue;
            }

            // Do not allow duplicate financial metadata fields.
            if (isset($seenFields[$name])) {
                throw new InvalidArgumentException(
                    'Duplicate callback metadata field.'
                );
            }

            $seenFields[$name] = true;

            $value = $item->Value ?? null;

            if ($value === null) {
                continue;
            }

            switch ($name) {
                case 'Amount':
                    $payload['amount_minor'] =
                        $this->normalizeAmount($value);

                    break;

                case 'MpesaReceiptNumber':
                    $payload['receipt_number'] =
                        $this->validateReceiptNumber($value);

                    break;

                case 'TransactionDate':
                    $payload['transaction_date'] =
                        $this->normalizeTransactionDate($value);

                    break;

                case 'PhoneNumber':
                    $payload['phone_last_four'] =
                        $this->normalizePhoneLastFour($value);

                    break;
            }
        }

        return $payload;
    }

    /**
     * Validate provider-generated identifiers.
     */
    private function validateReference(mixed $value): string
    {
        if (
            ! is_string($value)
            || preg_match(
                '/\A[A-Za-z0-9_-]{1,150}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid provider reference.'
            );
        }

        return $value;
    }

    /**
     * Normalize canonical, non-negative result codes.
     */
    private function normalizeResultCode(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (
            ! is_string($value)
            || preg_match(
                '/\A(?:0|[1-9][0-9]{0,9})\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid result code.'
            );
        }

        return $value;
    }

    /**
     * Convert a reported decimal KES amount to minor units.
     */
    private function normalizeAmount(mixed $value): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value) && is_finite($value)) {
            $value = json_encode(
                $value,
                JSON_PRESERVE_ZERO_FRACTION
            );
        }

        if (
            ! is_string($value)
            || preg_match(
                '/\A(0|[1-9][0-9]{0,8})(?:\.([0-9]{1,2}))?\z/',
                $value,
                $matches
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid callback amount.'
            );
        }

        // Convert using integer arithmetic.
        $wholeShillings = (int) $matches[1];

        $fraction = (int) str_pad(
            $matches[2] ?? '',
            2,
            '0',
            STR_PAD_RIGHT
        );

        $amountMinor = ($wholeShillings * 100) + $fraction;

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException(
                'Invalid callback amount.'
            );
        }

        return $amountMinor;
    }

    /**
     * Validate the reported M-Pesa receipt number.
     */
    private function validateReceiptNumber(mixed $value): string
    {
        if (
            ! is_string($value)
            || preg_match(
                '/\A[A-Za-z0-9]{1,64}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid receipt number.'
            );
        }

        return $value;
    }

    /**
     * Preserve the reported transaction timestamp.
     */
    private function normalizeTransactionDate(
        mixed $value
    ): string {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (
            ! is_string($value)
            || preg_match('/\A[0-9]{14}\z/', $value) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid transaction date.'
            );
        }

        return $value;
    }

    /**
     * Retain only the final four digits of the reported phone.
     */
    private function normalizePhoneLastFour(
        mixed $value
    ): string {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (
            ! is_string($value)
            || preg_match(
                '/\A254[17][0-9]{8}\z/',
                $value
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid callback phone number.'
            );
        }

        return substr($value, -4);
    }
}
