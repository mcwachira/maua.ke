<?php

namespace App\Services\Payments\Mpesa;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaStkPushService
{
    public function __construct(
        private readonly MpesaAccessTokenService $accessTokenService
    ) {}

    /**
     * Submit a sandbox STK Push request.
     *
     * An accepted request does not mean payment has succeeded.
     *
     * @return array{
     *     MerchantRequestID: string,
     *     CheckoutRequestID: string,
     *     ResponseCode: string
     * }
     */
    public function initiate(
        string $phoneNumber,
        mixed $amountMinor,
        string $accountReference,
        ?Closure $beforeSubmission = null
    ): array {
        $phoneNumber = $this->normalizePhoneNumber($phoneNumber);

        $amount = $this->convertAmount($amountMinor);

        $this->validateAccountReference($accountReference);

        // Restrict payment initiation to sandbox during development.
        if (config('services.mpesa.environment') !== 'sandbox') {
            throw new RuntimeException(
                'M-Pesa STK Push currently requires sandbox mode.'
            );
        }

        $baseUrl = config('services.mpesa.base_urls.sandbox');

        if ($baseUrl !== 'https://sandbox.safaricom.co.ke') {
            throw new RuntimeException(
                'Invalid M-Pesa base URL configuration.'
            );
        }

        // Retrieve business credentials.
        $shortcode = config('services.mpesa.shortcode');

        $passkey = config('services.mpesa.passkey');

        if (is_int($shortcode)) {
            $shortcode = (string) $shortcode;
        }

        if (
            ! is_string($shortcode)
            || preg_match('/\A[0-9]{1,12}\z/', $shortcode) !== 1
            || trim($shortcode, '0') === ''
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa business shortcode.'
            );
        }

        // Retrieve the configured merchant transaction type.
        $transactionType = config(
            'services.mpesa.transaction_type'
        );

        // Only support recognized M-Pesa transaction types.
        if (
            ! in_array(
                $transactionType,
                [
                    'CustomerPayBillOnline',
                    'CustomerBuyGoodsOnline',
                ],
                true
            )
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa transaction type configuration.'
            );
        }

        // Retrieve the merchant receiving the payment.
        $partyB = config('services.mpesa.party_b');

        if (is_int($partyB)) {
            $partyB = (string) $partyB;
        }

        // Validate the receiving merchant number.
        if (
            ! is_string($partyB)
            || preg_match('/\A[0-9]{1,12}\z/', $partyB) !== 1
            || trim($partyB, '0') === ''
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa receiving merchant configuration.'
            );
        }

        // Our supported PayBill configuration requires the
        // business shortcode and receiving PayBill to match.
        if (
            $transactionType === 'CustomerPayBillOnline'
            && $shortcode !== $partyB
        ) {
            throw new RuntimeException(
                'M-Pesa PayBill shortcode and receiving merchant must match.'
            );
        }

        if (
            ! is_string($passkey)
            || preg_match('/\A[!-~]+\z/', $passkey) !== 1
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa passkey configuration.'
            );
        }

        // Validate the configured callback URL.
        $callbackUrl = $this->validateCallbackUrl(
            config('services.mpesa.callback_url')
        );

        // Validate HTTP timeout configuration.
        $timeout = $this->validateTimeout(
            config('services.mpesa.timeout', 30)
        );

        $connectTimeout = $this->validateTimeout(
            config('services.mpesa.connect_timeout', 10)
        );

        if ($connectTimeout > $timeout) {
            throw new RuntimeException(
                'Invalid M-Pesa HTTP timeout configuration.'
            );
        }

        // Reuse our existing authentication service.
        $accessToken = $this->accessTokenService->getAccessToken();

        // Generate the timestamp immediately before submission.
        $timestamp = CarbonImmutable::now('Africa/Nairobi')
            ->format('YmdHis');

        $password = base64_encode(
            $shortcode.$passkey.$timestamp
        );

        // Construct the configured M-Pesa payment request.
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => $transactionType,
            'Amount' => $amount,
            'PartyA' => $phoneNumber,
            'PartyB' => $partyB,
            'PhoneNumber' => $phoneNumber,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => $accountReference,
            'TransactionDesc' => 'Maua order',
        ];

        // Allow the application to durably reserve this submission
        // after validation and authentication, but before the HTTP request.
        if ($beforeSubmission !== null) {
            $beforeSubmission([
                'environment' => 'sandbox',
                'BusinessShortCode' => $shortcode,
                'PartyB' => $partyB,
                'TransactionType' => $transactionType,
                'Amount' => $amount,
                'AccountReference' => $accountReference,
                'phone_last_four' => substr($phoneNumber, -4),
            ]);
        }
        // Never automatically retry a payment initiation request.
        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($accessToken)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post(
                    $baseUrl.'/mpesa/stkpush/v1/processrequest',
                    $payload
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'M-Pesa STK Push outcome is unknown.'
            );
        }

        // A failed HTTP response does not prove that
        // Safaricom did not receive the request.
        if (! $response->successful()) {
            throw new RuntimeException(
                'M-Pesa STK Push outcome is unknown.'
            );
        }

        $result = $response->json();

        if (
            ! is_array($result)
            || array_key_exists('errorCode', $result)
            || ! in_array(
                $result['ResponseCode'] ?? null,
                [0, '0'],
                true
            )
        ) {
            throw new RuntimeException(
                'M-Pesa STK Push outcome is unknown.'
            );
        }

        $merchantRequestId = $result['MerchantRequestID'] ?? null;

        $checkoutRequestId = $result['CheckoutRequestID'] ?? null;

        if (
            ! $this->isValidProviderReference($merchantRequestId)
            || ! $this->isValidProviderReference($checkoutRequestId)
        ) {
            throw new RuntimeException(
                'M-Pesa STK Push outcome is unknown.'
            );
        }

        // Return only explicitly allowed provider fields.
        return [
            'MerchantRequestID' => $merchantRequestId,
            'CheckoutRequestID' => $checkoutRequestId,
            'ResponseCode' => '0',
        ];
    }

    /**
     * Normalize a Kenyan mobile number to international format.
     */
    private function normalizePhoneNumber(
        string $phoneNumber
    ): string {
        $phoneNumber = trim($phoneNumber);

        if (
            preg_match(
                '/\A0([17][0-9]{8})\z/',
                $phoneNumber,
                $matches
            ) === 1
        ) {
            return '254'.$matches[1];
        }

        if (
            preg_match(
                '/\A\+?(254[17][0-9]{8})\z/',
                $phoneNumber,
                $matches
            ) === 1
        ) {
            return $matches[1];
        }

        throw new RuntimeException(
            'Invalid Kenyan mobile phone number.'
        );
    }

    /**
     * Convert integer minor units to whole Kenyan shillings.
     */
    private function convertAmount(mixed $amountMinor): int
    {
        if (
            ! is_int($amountMinor)
            || $amountMinor <= 0
            || $amountMinor % 100 !== 0
        ) {
            throw new RuntimeException(
                'M-Pesa requires a positive whole-shilling amount.'
            );
        }

        return intdiv($amountMinor, 100);
    }

    /**
     * Validate our short, alphanumeric account reference.
     */
    private function validateAccountReference(
        string $accountReference
    ): void {
        if (
            preg_match(
                '/\A[A-Za-z0-9]{1,12}\z/',
                $accountReference
            ) !== 1
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa account reference.'
            );
        }
    }

    /**
     * Validate the configured HTTPS callback URL.
     */
    private function validateCallbackUrl(mixed $value): string
    {
        if (
            ! is_string($value)
            || filter_var($value, FILTER_VALIDATE_URL) === false
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa callback URL configuration.'
            );
        }

        $parts = parse_url($value);

        if (
            ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || isset($parts['query'])
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa callback URL configuration.'
            );
        }

        return $value;
    }

    /**
     * Validate identifiers returned by the provider.
     */
    private function isValidProviderReference(
        mixed $value
    ): bool {
        return is_string($value)
            && preg_match(
                '/\A[A-Za-z0-9_-]{1,150}\z/',
                $value
            ) === 1;
    }

    /**
     * Validate HTTP timeout configuration.
     */
    private function validateTimeout(mixed $value): int
    {
        if (
            ! is_int($value)
            && (
                ! is_string($value)
                || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1
            )
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa HTTP timeout configuration.'
            );
        }

        $validatedTimeout = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 45,
                ],
            ]
        );

        if ($validatedTimeout === false) {
            throw new RuntimeException(
                'Invalid M-Pesa HTTP timeout configuration.'
            );
        }

        return $validatedTimeout;
    }
}
