<?php

namespace App\Services\Payments\Mpesa;

use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\DTOs\PaymentVerificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaProvider implements PaymentProviderInterface
{
    public function __construct(
        private readonly MpesaAccessTokenService $accessTokenService
    ) {}

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Mpesa;
    }

    public function verifyPayment(
        string $providerReference
    ): PaymentVerificationResult {
        // Validate the original CheckoutRequestID.
        if (
            preg_match(
                '/\A[A-Za-z0-9_-]{1,150}\z/',
                $providerReference
            ) !== 1
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa checkout request reference.'
            );
        }

        // Retrieve the configured environment.
        $environment = config('services.mpesa.environment');

        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException(
                'Invalid M-Pesa environment.'
            );
        }

        // Resolve and validate the provider endpoint.
        $baseUrl = config(
            'services.mpesa.base_urls.'.$environment
        );

        $expectedBaseUrl = match ($environment) {
            'sandbox' => 'https://sandbox.safaricom.co.ke',
            'production' => 'https://api.safaricom.co.ke',
        };

        if ($baseUrl !== $expectedBaseUrl) {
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

        // Validate the business shortcode.
        if (
            ! is_string($shortcode)
            || preg_match('/\A[0-9]{1,12}\z/', $shortcode) !== 1
            || trim($shortcode, '0') === ''
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa business shortcode.'
            );
        }

        // Validate the passkey.
        if (
            ! is_string($passkey)
            || preg_match('/\A[!-~]+\z/', $passkey) !== 1
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa passkey configuration.'
            );
        }

        // Validate the HTTP timeout configuration.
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

        // Retrieve an access token using our existing service.
        $accessToken = $this->accessTokenService->getAccessToken();

        // Generate the timestamp immediately before the query.
        $timestamp = CarbonImmutable::now('Africa/Nairobi')
            ->format('YmdHis');

        // Generate the Daraja request password.
        $password = base64_encode(
            $shortcode.$passkey.$timestamp
        );

        // Build the STK Query request payload.
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => $password,
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $providerReference,
        ];

        // Query Daraja for the transaction outcome.
        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($accessToken)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post(
                    $baseUrl.'/mpesa/stkpushquery/v1/query',
                    $payload
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'Unable to connect to the M-Pesa verification service.'
            );
        }

        // An unsuccessful HTTP request cannot establish non-payment.
        if (! $response->successful()) {
            throw new RuntimeException(
                'M-Pesa payment verification request failed.'
            );
        }

        return $this->interpretQueryResponse(
            $providerReference,
            $response->json()
        );
    }

    /**
     * Interpret the provider response conservatively.
     */
    private function interpretQueryResponse(
        string $providerReference,
        mixed $response
    ): PaymentVerificationResult {
        $queriedAt = CarbonImmutable::now('UTC');

        $status = PaymentVerificationStatus::Unknown;

        $resultCode = null;

        $evidence = [];

        if (
            is_array($response)
            && ! array_key_exists('errorCode', $response)
            && ($response['CheckoutRequestID'] ?? null)
            === $providerReference
            && in_array(
                $response['ResponseCode'] ?? null,
                [0, '0'],
                true
            )
        ) {
            $resultCode = $this->normalizeResultCode(
                $response['ResultCode'] ?? null
            );

            // Retain only explicitly allowed response fields.
            $evidence = [
                'CheckoutRequestID' => $providerReference,
                'ResponseCode' => '0',
                'ResultCode' => $resultCode,
            ];

            // A successful transaction outcome must be explicit.
            if ($resultCode === '0') {
                $status = PaymentVerificationStatus::Paid;
            }

            // All other outcomes remain inconclusive until
            // their financial meaning and finality are verified.
        }

        return new PaymentVerificationResult(
            provider: $this->provider(),
            providerReference: $providerReference,
            status: $status,
            queriedAt: $queriedAt,
            resultCode: $resultCode,
            resultDescription: null,
            payload: $evidence
        );
    }

    /**
     * Normalize a canonical non-negative provider result code.
     */
    private function normalizeResultCode(
        mixed $value
    ): ?string {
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
            return null;
        }

        return $value;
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
