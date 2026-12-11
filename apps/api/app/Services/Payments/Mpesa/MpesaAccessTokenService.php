<?php

namespace App\Services\Payments\Mpesa;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MpesaAccessTokenService
{
    public function getAccessToken(): string
    {
        // Retrieve M-Pesa configuration.
        $environment = config('services.mpesa.environment');
        $consumerKey = config('services.mpesa.consumer_key');
        $consumerSecret = config('services.mpesa.consumer_secret');

        // Validate the configured environment.
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException(
                'Invalid M-Pesa environment.'
            );
        }

        // Validate the consumer credentials.
        if (
            ! is_string($consumerKey)
            || trim($consumerKey) === ''
            || ! is_string($consumerSecret)
            || trim($consumerSecret) === ''
        ) {
            throw new RuntimeException(
                'M-Pesa consumer credentials are not configured.'
            );
        }

        // Resolve the configured base URL.
        $baseUrl = config(
            'services.mpesa.base_urls.'.$environment
        );

        // Define trusted endpoints.
        $expectedBaseUrl = match ($environment) {
            'sandbox' => 'https://sandbox.safaricom.co.ke',
            'production' => 'https://api.safaricom.co.ke',
        };

        // Reject untrusted or incorrectly configured endpoints.
        if (
            ! is_string($baseUrl)
            || $baseUrl !== $expectedBaseUrl
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa base URL configuration.'
            );
        }

        // Validate HTTP timeout configuration.
        $timeout = $this->validateTimeout(
            config('services.mpesa.timeout', 30)
        );

        $connectTimeout = $this->validateTimeout(
            config('services.mpesa.connect_timeout', 10)
        );

        // Connection timeout cannot exceed the total request timeout.
        if ($connectTimeout > $timeout) {
            throw new RuntimeException(
                'Invalid M-Pesa HTTP timeout configuration.'
            );
        }

        // Generate a credential-specific cache fingerprint.
        $credentialFingerprint = hash_hmac(
            'sha256',
            $environment.':'.$consumerKey,
            $consumerSecret
        );

        // Build an environment-specific cache key.
        $cacheKey = 'payments:mpesa:oauth:'
            .$environment.':'.$credentialFingerprint;

        // First cache lookup.
        $cachedToken = $this->getCachedToken($cacheKey);

        if ($cachedToken !== null) {
            return $cachedToken;
        }

        // Coordinate authentication between application processes.
        $lock = Cache::lock($cacheKey.':lock', 60);

        // Attempt to acquire the authentication lock.
        try {
            $lock->block(2);
        } catch (LockTimeoutException) {
            throw new RuntimeException(
                'M-Pesa authentication is temporarily busy.'
            );
        }

        try {
            // Second cache lookup.
            // Another process may have populated the cache
            // while we were waiting for the lock.
            $cachedToken = $this->getCachedToken($cacheKey);

            if ($cachedToken !== null) {
                return $cachedToken;
            }

            // Authenticate only after acquiring the lock.
            return $this->requestAccessToken(
                $baseUrl,
                $consumerKey,
                $consumerSecret,
                $timeout,
                $connectTimeout,
                $cacheKey
            );
        } finally {
            // Release the acquired lock after success or failure.
            $lock->release();
        }
    }

    /**
     * Request, validate and cache a new Daraja access token.
     */
    private function requestAccessToken(
        string $baseUrl,
        string $consumerKey,
        string $consumerSecret,
        int $timeout,
        int $connectTimeout,
        string $cacheKey
    ): string {
        // Record when the authentication request begins.
        $requestStartedAt = hrtime(true);

        // Request an OAuth access token from Daraja.
        try {
            $response = Http::acceptJson()
                ->withBasicAuth($consumerKey, $consumerSecret)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->get(
                    rtrim($baseUrl, '/').'/oauth/v1/generate',
                    [
                        'grant_type' => 'client_credentials',
                    ]
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'Unable to connect to the M-Pesa authentication service.'
            );
        }

        // Ensure the authentication request succeeded.
        if (! $response->successful()) {
            throw new RuntimeException(
                'M-Pesa authentication failed.'
            );
        }

        // Extract the access token and expiration period.
        $accessToken = $response->json('access_token');
        $expiresIn = $response->json('expires_in');

        // Validate the access token.
        if (
            ! is_string($accessToken)
            || preg_match(
                '/\A[A-Za-z0-9._~+\/-]+=*\z/',
                $accessToken
            ) !== 1
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa access token response.'
            );
        }

        // Validate the token expiration period.
        if (
            (! is_int($expiresIn) && ! is_string($expiresIn))
            || filter_var(
                $expiresIn,
                FILTER_VALIDATE_INT,
                [
                    'options' => [
                        'min_range' => 1,
                    ],
                ]
            ) === false
        ) {
            throw new RuntimeException(
                'Invalid M-Pesa access token expiration.'
            );
        }

        // Calculate the authentication request duration.
        $elapsedSeconds = (int) ceil(
            (hrtime(true) - $requestStartedAt) / 1_000_000_000
        );

        // Calculate the remaining provider-reported token lifetime.
        $remainingLifetime = (int) $expiresIn - $elapsedSeconds;

        // Require sufficient lifetime for an authenticated operation.
        $minimumUsableLifetime = $timeout + 5;

        // Reject tokens with insufficient remaining lifetime.
        if ($remainingLifetime < $minimumUsableLifetime) {
            throw new RuntimeException(
                'Insufficient M-Pesa access token lifetime.'
            );
        }

        // Limit the maximum lifetime used for caching.
        $tokenLifetime = min((int) $expiresIn, 3600);

        // Refresh tokens before their reported expiration.
        $safetyBuffer = 60;

        // Calculate the safe cache lifetime.
        $cacheTtl = $tokenLifetime
            - $safetyBuffer
            - $elapsedSeconds;

        // Cache only tokens with a positive remaining cache lifetime.
        if ($cacheTtl > 0) {
            Cache::put(
                $cacheKey,
                $accessToken,
                $cacheTtl
            );
        }

        return $accessToken;
    }

    /**
     * Retrieve a structurally valid cached access token.
     */
    private function getCachedToken(string $cacheKey): ?string
    {
        $cachedToken = Cache::get($cacheKey);

        if (
            is_string($cachedToken)
            && preg_match(
                '/\A[A-Za-z0-9._~+\/-]+=*\z/',
                $cachedToken
            ) === 1
        ) {
            return $cachedToken;
        }

        return null;
    }

    /**
     * Validate and normalize an HTTP timeout configuration value.
     */
    private function validateTimeout(mixed $value): int
    {
        // Accept only integers or canonical positive integer strings.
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

        // Validate the supported timeout range.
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
