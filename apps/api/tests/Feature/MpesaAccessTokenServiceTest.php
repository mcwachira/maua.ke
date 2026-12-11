<?php

namespace Tests\Feature;

use App\Services\Payments\Mpesa\MpesaAccessTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MpesaAccessTokenServiceTest extends TestCase
{
    /**
     * A basic feature test example.
     */
    public function test_can_create_retrieve_access_token_from_daraja(): void
    {
        // Configure test credentials.
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        // Prevent accidental real HTTP requests.
        Http::preventStrayRequests();

        // simulate the successful daraja token

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        // Resolve the authentication service.
        $service = app(MpesaAccessTokenService::class);

        // Retrieve the access token.
        $token = $service->getAccessToken();

        // Verify the returned token.
        $this->assertSame('test-access-token', $token);

        // Verify the authentication request.
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
                && $request->hasHeader(
                    'Authorization',
                    'Basic '.base64_encode(
                        'test-consumer-key:test-consumer-secret'
                    )
                );
        });

        // Ensure only one HTTP request was made.
        Http::assertSentCount(1);
    }

    #[DataProvider('missingCredentials')]
    public function test_rejects_missing_consumer_credentials(
        ?string $consumerKey,
        ?string $consumerSecret
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => $consumerKey,
            'services.mpesa.consumer_secret' => $consumerSecret,
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake();

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();

            $this->fail(
                'Expected missing credentials to be rejected.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa consumer credentials are not configured.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public static function missingCredentials(): array
    {
        return [
            'null consumer key' => [
                null,
                'test-consumer-secret',
            ],

            'empty consumer key' => [
                '',
                'test-consumer-secret',
            ],

            'whitespace consumer key' => [
                '   ',
                'test-consumer-secret',
            ],

            'null consumer secret' => [
                'test-consumer-key',
                null,
            ],

            'empty consumer secret' => [
                'test-consumer-key',
                '',
            ],

            'whitespace consumer secret' => [
                'test-consumer-key',
                '   ',
            ],

            'both credentials missing' => [
                null,
                null,
            ],
        ];
    }

    #[DataProvider('invalidEnvironments')]
    public function test_rejects_invalid_mpesa_environment(
        ?string $environment
    ): void {
        config([
            'services.mpesa.environment' => $environment,
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake();

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();

            $this->fail(
                'Expected invalid environment to be rejected.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa environment.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public static function invalidEnvironments(): array
    {
        return [
            'null environment' => [null],

            'empty environment' => [''],

            'whitespace environment' => ['   '],

            'development environment' => ['development'],

            'staging environment' => ['staging'],

            'testing environment' => ['testing'],

            'live environment' => ['live'],

            'uppercase sandbox' => ['SANDBOX'],

            'uppercase production' => ['PRODUCTION'],

            'environment with whitespace' => ['sandbox '],

            'external URL' => ['https://example.com'],
        ];
    }

    #[DataProvider('invalidBaseUrls')]
    public function test_rejects_invalid_mpesa_base_url(
        string $environment,
        ?string $baseUrl
    ): void {

        config([
            'services.mpesa.environment' => $environment,
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.'.$environment => $baseUrl,
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            '*' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);
        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();

            $this->fail(
                'Expected invalid M-Pesa base URL to be rejected.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa base URL configuration.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public static function invalidBaseUrls(): array
    {
        return [
            'missing base URL' => [
                'sandbox',
                null,
            ],

            'empty base URL' => [
                'sandbox',
                '',
            ],

            'whitespace base URL' => [
                'sandbox',
                '   ',
            ],

            'insecure HTTP connection' => [
                'sandbox',
                'http://sandbox.safaricom.co.ke',
            ],

            'external domain' => [
                'sandbox',
                'https://example.com',
            ],

            'misleading Safaricom domain' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke.example.com',
            ],

            'production URL in sandbox environment' => [
                'sandbox',
                'https://api.safaricom.co.ke',
            ],

            'sandbox URL in production environment' => [
                'production',
                'https://sandbox.safaricom.co.ke',
            ],

            'unexpected URL path' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke/custom',
            ],

            'unexpected query parameter' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke?test=1',
            ],

            'unexpected port' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke:8443',
            ],

            'URL containing user information' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke@example.com',
            ],

            'unexpected URL fragment' => [
                'sandbox',
                'https://sandbox.safaricom.co.ke#fragment',
            ],
        ];
    }

    public function test_can_retrieved_access_token_using_production_endpoint(): void
    {
        config([
            'services.mpesa.environment' => 'production',

            'services.mpesa.consumer_key' => 'production-test-key',

            'services.mpesa.consumer_secret' => 'production-test-secret',

            'services.mpesa.base_urls' => [
                'sandbox' => 'https://sandbox.safaricom.co.ke',
                'production' => 'https://api.safaricom.co.ke',
            ],

            'services.mpesa.timeout' => 30,

            'services.mpesa.connect_timeout' => 10,

            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'production-test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);
        $service = app(MpesaAccessTokenService::class);

        $token = $service->getAccessToken();

        $this->assertSame(
            'production-test-access-token',
            $token
        );

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
                && $request->hasHeader(
                    'Authorization',
                    'Basic '.base64_encode(
                        'production-test-key:production-test-secret'
                    )
                );
        });

        Http::assertNotSent(function (Request $request): bool {
            return str_contains(
                $request->url(),
                'sandbox.safaricom.co.ke'
            );
        });

        Http::assertSentCount(1);
    }

    #[DataProvider('invalidHttpTimeouts')]
    public function test_rejects_invalid_http_timeout_configuration(
        int $timeout,
        int $connectTimeout
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => $timeout,
            'services.mpesa.connect_timeout' => $connectTimeout,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake();

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa HTTP timeout configuration.',
                $exception->getMessage()
            );

            Http::assertNothingSent();

            return;
        }

        $this->fail(
            'Expected invalid HTTP timeout configuration to be rejected.'
        );
    }

    public static function invalidHttpTimeouts(): array
    {
        return [
            'zero request timeout' => [
                0,
                10,
            ],

            'negative request timeout' => [
                -30,
                10,
            ],

            'zero connection timeout' => [
                30,
                0,
            ],

            'negative connection timeout' => [
                30,
                -10,
            ],

            'both timeouts zero' => [
                0,
                0,
            ],

            'both timeouts negative' => [
                -30,
                -10,
            ],
        ];
    }

    #[DataProvider('authenticationFailureStatuses')]
    public function test_handles_http_authentication_failure(
        int $statusCode
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'errorCode' => 'AUTH_ERROR',
                'errorMessage' => 'Sensitive provider error details.',
            ], $statusCode),
        ]);

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'M-Pesa authentication failed.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'Sensitive provider error details.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'test-consumer-secret',
                $exception->getMessage()
            );

            Http::assertSentCount(1);

            return;
        }

        $this->fail(
            'Expected M-Pesa authentication failure.'
        );
    }

    public static function authenticationFailureStatuses(): array
    {
        return [
            'bad request' => [400],

            'unauthorized' => [401],

            'forbidden' => [403],

            'endpoint not found' => [404],

            'too many requests' => [429],

            'internal server error' => [500],

            'bad gateway' => [502],

            'service unavailable' => [503],

            'gateway timeout' => [504],
        ];
    }

    public function test_handles_mpesa_connection_failure(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake(function (Request $request) {
            throw new ConnectionException(
                'Sensitive network diagnostic information.'
            );
        });

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Unable to connect to the M-Pesa authentication service.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'Sensitive network diagnostic information.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'test-consumer-secret',
                $exception->getMessage()
            );

            $this->assertNull(
                $exception->getPrevious()
            );

            return;
        }

        $this->fail(
            'Expected M-Pesa connection failure.'
        );
    }

    #[DataProvider('invalidAccessTokens')]
    public function test_rejects_invalid_access_token_response(
        array $payload
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response(
                $payload,
                200
            ),
        ]);

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa access token response.',
                $exception->getMessage()
            );

            Http::assertSentCount(1);

            return;
        }

        $this->fail(
            'Expected invalid access token response to be rejected.'
        );
    }

    public static function invalidAccessTokens(): array
    {
        return [
            'missing access token' => [
                [
                    'expires_in' => '3599',
                ],
            ],

            'null access token' => [
                [
                    'access_token' => null,
                    'expires_in' => '3599',
                ],
            ],

            'empty access token' => [
                [
                    'access_token' => '',
                    'expires_in' => '3599',
                ],
            ],

            'whitespace access token' => [
                [
                    'access_token' => '   ',
                    'expires_in' => '3599',
                ],
            ],

            'integer access token' => [
                [
                    'access_token' => 123456,
                    'expires_in' => '3599',
                ],
            ],

            'boolean access token' => [
                [
                    'access_token' => true,
                    'expires_in' => '3599',
                ],
            ],

            'array access token' => [
                [
                    'access_token' => ['invalid-token'],
                    'expires_in' => '3599',
                ],
            ],

            'token containing spaces' => [
                [
                    'access_token' => 'invalid access token',
                    'expires_in' => '3599',
                ],
            ],

            'token containing newline' => [
                [
                    'access_token' => "invalid\ntoken",
                    'expires_in' => '3599',
                ],
            ],

            'token containing carriage return' => [
                [
                    'access_token' => "invalid\rtoken",
                    'expires_in' => '3599',
                ],
            ],

            'token containing tab' => [
                [
                    'access_token' => "invalid\ttoken",
                    'expires_in' => '3599',
                ],
            ],

            'token containing invalid characters' => [
                [
                    'access_token' => 'invalid@token!',
                    'expires_in' => '3599',
                ],
            ],

            'token containing misplaced padding' => [
                [
                    'access_token' => 'invalid=token',
                    'expires_in' => '3599',
                ],
            ],
        ];
    }

    #[DataProvider('invalidTokenExpirations')]
    public function test_rejects_invalid_access_token_expiration(
        array $payload
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response(
                $payload,
                200
            ),
        ]);

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa access token expiration.',
                $exception->getMessage()
            );

            Http::assertSentCount(1);

            return;
        }

        $this->fail(
            'Expected invalid token expiration to be rejected.'
        );
    }

    public static function invalidTokenExpirations(): array
    {
        return [
            'missing expiration' => [
                [
                    'access_token' => 'test-access-token',
                ],
            ],

            'null expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => null,
                ],
            ],

            'empty expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '',
                ],
            ],

            'whitespace expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '   ',
                ],
            ],

            'zero integer expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => 0,
                ],
            ],

            'zero string expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '0',
                ],
            ],

            'negative integer expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => -3600,
                ],
            ],

            'negative string expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '-3600',
                ],
            ],

            'decimal expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => 3599.5,
                ],
            ],

            'decimal string expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '3599.5',
                ],
            ],

            'boolean true expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => true,
                ],
            ],

            'boolean false expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => false,
                ],
            ],

            'array expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => [3599],
                ],
            ],

            'non-numeric expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => 'invalid',
                ],
            ],

            'expiration containing units' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '3599 seconds',
                ],
            ],

            'integer overflow expiration' => [
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '999999999999999999999999',
                ],
            ],
        ];
    }

    public function test_accepts_integer_access_token_expiration(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 3599,
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        $token = $service->getAccessToken();

        $this->assertSame('test-access-token', $token);
        Http::assertSentCount(1);
    }

    public function test_reject_non_json_authentication_response(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response(
                '<html><body>Service unavailable</body></html>',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $service = app(MpesaAccessTokenService::class);

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Invalid M-Pesa access token response.',
                $exception->getMessage()
            );

            Http::assertSentCount(1);

            return;
        }

        $this->fail(
            'Expected non-JSON authentication response to be rejected.'
        );
    }

    public function test_reuses_cached_access_token(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $firstService = app(MpesaAccessTokenService::class);

        $firstToken = $firstService->getAccessToken();

        $secondService = app(MpesaAccessTokenService::class);

        $secondToken = $secondService->getAccessToken();

        $this->assertSame(
            'test-access-token',
            $firstToken
        );

        $this->assertSame(
            'test-access-token',
            $secondToken
        );

        Http::assertSentCount(1);
    }

    public function test_different_consumer_keys_use_separate_cached_tokens(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'merchant-a-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'merchant-a-access-token',
                    'expires_in' => '3599',
                ], 200)
                ->push([
                    'access_token' => 'merchant-b-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        // Authenticate using Merchant A's credentials.
        $merchantAService = app(MpesaAccessTokenService::class);

        $merchantAToken = $merchantAService->getAccessToken();

        // Switch to Merchant B's credentials.
        config([
            'services.mpesa.consumer_key' => 'merchant-b-key',
        ]);

        $merchantBService = app(MpesaAccessTokenService::class);

        $merchantBToken = $merchantBService->getAccessToken();

        // Verify that each merchant receives a different token.
        $this->assertSame(
            'merchant-a-access-token',
            $merchantAToken
        );

        $this->assertSame(
            'merchant-b-access-token',
            $merchantBToken
        );

        $this->assertNotSame(
            $merchantAToken,
            $merchantBToken
        );

        // Retrieve Merchant B's cached token.
        $this->assertSame(
            'merchant-b-access-token',
            $merchantBService->getAccessToken()
        );

        // Switch back to Merchant A.
        config([
            'services.mpesa.consumer_key' => 'merchant-a-key',
        ]);

        // Retrieve Merchant A's original cached token.
        $this->assertSame(
            'merchant-a-access-token',
            app(MpesaAccessTokenService::class)->getAccessToken()
        );

        // Each merchant should authenticate exactly once.
        Http::assertSentCount(2);

        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader(
                'Authorization',
                'Basic '.base64_encode(
                    'merchant-a-key:test-consumer-secret'
                )
            );
        });

        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader(
                'Authorization',
                'Basic '.base64_encode(
                    'merchant-b-key:test-consumer-secret'
                )
            );
        });
    }

    public function test_rotated_consumer_secret_uses_new_cached_token(): void
    {

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'original-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'original-access-token',
                    'expires_in' => '3599',
                ], 200)
                ->push([
                    'access_token' => 'rotated-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Authenticate using the original credentials.
        $originalToken = $service->getAccessToken();

        $this->assertSame(
            'original-access-token',
            $originalToken
        );

        // Simulate Consumer Secret rotation.
        config([
            'services.mpesa.consumer_secret' => 'rotated-consumer-secret',
        ]);

        // Request a token using the replacement secret.
        $rotatedToken = $service->getAccessToken();

        $this->assertSame(
            'rotated-access-token',
            $rotatedToken
        );

        // Verify that the new token is cached.
        $this->assertSame(
            'rotated-access-token',
            $service->getAccessToken()
        );

        // Only two authentication requests should be made.
        Http::assertSentCount(2);

        // Verify authentication with the original credentials.
        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader(
                'Authorization',
                'Basic '.base64_encode(
                    'test-consumer-key:original-consumer-secret'
                )
            );
        });

        // Verify authentication with the rotated credentials.
        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader(
                'Authorization',
                'Basic '.base64_encode(
                    'test-consumer-key:rotated-consumer-secret'
                )
            );
        });
    }

    public function test_sandbox_and_production_use_separate_cached_tokens(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',

            'services.mpesa.base_urls' => [
                'sandbox' => 'https://sandbox.safaricom.co.ke',
                'production' => 'https://api.safaricom.co.ke',
            ],

            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'sandbox-access-token',
                'expires_in' => '3599',
            ], 200),

            'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'production-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Authenticate against the sandbox environment.
        $sandboxToken = $service->getAccessToken();

        $this->assertSame(
            'sandbox-access-token',
            $sandboxToken
        );

        // Switch to the production environment.
        config([
            'services.mpesa.environment' => 'production',
        ]);

        $productionToken = $service->getAccessToken();

        $this->assertSame(
            'production-access-token',
            $productionToken
        );

        // Ensure the environments have different tokens.
        $this->assertNotSame(
            $sandboxToken,
            $productionToken
        );

        // Verify production token cache reuse.
        $this->assertSame(
            'production-access-token',
            $service->getAccessToken()
        );

        // Switch back to the sandbox environment.
        config([
            'services.mpesa.environment' => 'sandbox',
        ]);

        // Verify the original sandbox token is still cached.
        $this->assertSame(
            'sandbox-access-token',
            $service->getAccessToken()
        );

        // Each environment must authenticate exactly once.
        Http::assertSentCount(2);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
        });

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && $request->url() === 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
        });

    }

    public function test_refreshes_access_token_after_cache_expiration(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'original-access-token',
                    'expires_in' => '120',
                ], 200)
                ->push([
                    'access_token' => 'refreshed-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $startedAt = now()->startOfSecond();

        $this->travelTo($startedAt);

        try {
            $service = app(MpesaAccessTokenService::class);

            // Retrieve the original access token.
            $this->assertSame(
                'original-access-token',
                $service->getAccessToken()
            );

            // Move forward by 30 seconds.
            $this->travelTo(
                $startedAt->copy()->addSeconds(30)
            );

            // The original token should still be cached.
            $this->assertSame(
                'original-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(1);

            // Move beyond the maximum cache lifetime.
            $this->travelTo(
                $startedAt->copy()->addSeconds(61)
            );

            // The expired cache entry should trigger authentication.
            $this->assertSame(
                'refreshed-access-token',
                $service->getAccessToken()
            );

            // Verify that the replacement token is also cached.
            $this->assertSame(
                'refreshed-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(2);
        } finally {
            $this->travelBack();
        }
    }

    #[DataProvider('shortLivedTokenExpirations')]
    public function test_does_not_cache_short_lived_access_tokens(
        int $expiresIn
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'short-lived-access-token',
                    'expires_in' => $expiresIn,
                ], 200)
                ->push([
                    'access_token' => 'replacement-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Retrieve the short-lived token.
        $this->assertSame(
            'short-lived-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);

        // The short-lived token should not have been cached.
        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        // The replacement token should be cached normally.
        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(2);
    }

    public static function shortLivedTokenExpirations(): array
    {
        return [
            'usable lifetime below safety buffer' => [45],

            'lifetime equal to safety buffer' => [60],
        ];
    }

    public function test_limits_maximum_access_token_cache_lifetime(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'long-lived-access-token',
                    'expires_in' => '86400',
                ], 200)
                ->push([
                    'access_token' => 'replacement-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $startedAt = now()->startOfSecond();

        $this->travelTo($startedAt);

        try {
            $service = app(MpesaAccessTokenService::class);

            // Retrieve the original token.
            $this->assertSame(
                'long-lived-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(1);

            // Move forward by 30 minutes.
            $this->travelTo(
                $startedAt->copy()->addMinutes(30)
            );

            // The original token should still be cached.
            $this->assertSame(
                'long-lived-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(1);

            // Move beyond our maximum cache lifetime.
            $this->travelTo(
                $startedAt->copy()->addSeconds(3541)
            );

            // Our application must request a replacement token.
            $this->assertSame(
                'replacement-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(2);

            // Verify that the replacement token is cached.
            $this->assertSame(
                'replacement-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(2);
        } finally {
            $this->travelBack();
        }
    }

    #[DataProvider('invalidCachedTokens')]
    public function test_recovers_from_invalid_cached_access_token(
        mixed $cachedToken
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        // Reconstruct the expected credential-specific cache key.
        $credentialFingerprint = hash_hmac(
            'sha256',
            'sandbox:test-consumer-key',
            'test-consumer-secret'
        );

        $cacheKey = 'payments:mpesa:oauth:sandbox:'
            .$credentialFingerprint;

        // Simulate an invalid cache entry.
        Cache::put(
            $cacheKey,
            $cachedToken,
            300
        );

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'replacement-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Verify that the invalid cached token is ignored.
        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        // Verify that the invalid cache entry was replaced.
        $this->assertSame(
            'replacement-access-token',
            Cache::get($cacheKey)
        );

        // Verify that subsequent requests reuse the replacement.
        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);
    }

    public static function invalidCachedTokens(): array
    {
        return [
            'empty cached token' => [''],

            'whitespace cached token' => ['   '],

            'integer cached token' => [123456],

            'boolean cached token' => [true],

            'array cached token' => [
                ['access_token' => 'invalid-token'],
            ],

            'cached token containing spaces' => [
                'invalid access token',
            ],

            'cached token containing newline' => [
                "invalid\ntoken",
            ],

            'cached token containing carriage return' => [
                "invalid\rtoken",
            ],

            'cached token containing tab' => [
                "invalid\ttoken",
            ],

            'cached token containing invalid characters' => [
                'invalid@token!',
            ],

            'cached token containing misplaced padding' => [
                'invalid=token',
            ],
        ];
    }

    #[DataProvider('unsuccessfulAuthenticationResponses')]
    public function test_does_not_cache_unsuccessful_authentication_responses(
        int $statusCode,
        array $payload,
        string $expectedException
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        $credentialFingerprint = hash_hmac(
            'sha256',
            'sandbox:test-consumer-key',
            'test-consumer-secret'
        );

        $cacheKey = 'payments:mpesa:oauth:sandbox:'
            .$credentialFingerprint;

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push($payload, $statusCode)
                ->push([
                    'access_token' => 'recovered-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        $caughtException = null;

        // The first authentication request must fail.
        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            $expectedException,
            $caughtException
        );

        // Verify that the failed response was not cached.
        $this->assertNull(
            Cache::get($cacheKey)
        );

        Http::assertSentCount(1);

        // Simulate the provider becoming available again.
        $this->assertSame(
            'recovered-access-token',
            $service->getAccessToken()
        );

        // Verify that the successful token is reused.
        $this->assertSame(
            'recovered-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(2);
    }

    public static function unsuccessfulAuthenticationResponses(): array
    {
        return [
            'unauthorized response' => [
                401,
                [
                    'errorCode' => 'AUTH_ERROR',
                    'errorMessage' => 'Invalid credentials',
                ],
                'M-Pesa authentication failed.',
            ],

            'service unavailable response' => [
                503,
                [
                    'errorCode' => 'SERVICE_UNAVAILABLE',
                    'errorMessage' => 'Service unavailable',
                ],
                'M-Pesa authentication failed.',
            ],

            'failed response containing valid-looking token' => [
                500,
                [
                    'access_token' => 'valid-looking-access-token',
                    'expires_in' => '3599',
                ],
                'M-Pesa authentication failed.',
            ],

            'successful http response with invalid token' => [
                200,
                [
                    'access_token' => 'invalid access token',
                    'expires_in' => '3599',
                ],
                'Invalid M-Pesa access token response.',
            ],

            'successful http response with invalid expiration' => [
                200,
                [
                    'access_token' => 'test-access-token',
                    'expires_in' => '0',
                ],
                'Invalid M-Pesa access token expiration.',
            ],
        ];
    }

    #[DataProvider('unusableTokenExpirations')]
    public function test_rejects_access_tokens_with_insufficient_lifetime(
        int $expiresIn
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        $credentialFingerprint = hash_hmac(
            'sha256',
            'sandbox:test-consumer-key',
            'test-consumer-secret'
        );

        $cacheKey = 'payments:mpesa:oauth:sandbox:'
            .$credentialFingerprint;

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'access_token' => 'unusable-access-token',
                    'expires_in' => $expiresIn,
                ], 200)
                ->push([
                    'access_token' => 'replacement-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        $caughtException = null;

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        // Verify that the unusable token was rejected.
        $this->assertSame(
            'Insufficient M-Pesa access token lifetime.',
            $caughtException
        );

        // Verify that the unusable token was not cached.
        $this->assertNull(
            Cache::get($cacheKey)
        );

        Http::assertSentCount(1);

        // Verify recovery on a subsequent authentication request.
        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        // Verify that the replacement token is cached.
        $this->assertSame(
            'replacement-access-token',
            Cache::get($cacheKey)
        );

        $this->assertSame(
            'replacement-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(2);
    }

    public static function unusableTokenExpirations(): array
    {
        return [
            'one second lifetime' => [1],

            'ten second lifetime' => [10],

            'lifetime equal to HTTP timeout' => [30],

            'lifetime below minimum usable lifetime' => [34],
        ];
    }

    #[DataProvider('malformedHttpTimeouts')]
    public function test_rejects_malformed_http_timeout_configuration(
        mixed $timeout,
        mixed $connectTimeout
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => $timeout,
            'services.mpesa.connect_timeout' => $connectTimeout,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        $caughtException = null;

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'Invalid M-Pesa HTTP timeout configuration.',
            $caughtException
        );

        Http::assertNothingSent();
    }

    public static function malformedHttpTimeouts(): array
    {
        return [
            'request timeout exceeds maximum' => [
                46, 10,
            ],

            'connection timeout exceeds request timeout' => [
                30, 31,
            ],

            'decimal request timeout' => [
                30.5, 10,
            ],

            'decimal connection timeout' => [
                30, 10.5,
            ],

            'malformed request timeout string' => [
                '30abc', 10,
            ],

            'malformed connection timeout string' => [
                30, '10abc',
            ],

            'boolean request timeout' => [
                true, 1,
            ],

            'boolean connection timeout' => [
                30, true,
            ],

            'scientific notation timeout' => [
                '3e1', 10,
            ],

            'timeout containing surrounding whitespace' => [
                ' 30 ', 10,
            ],
        ];
    }

    #[DataProvider('validHttpTimeouts')]
    public function test_accepts_valid_http_timeout_configuration(
        mixed $timeout,
        mixed $connectTimeout
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => $timeout,
            'services.mpesa.connect_timeout' => $connectTimeout,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        $this->assertSame(
            'test-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);
    }

    public static function validHttpTimeouts(): array
    {
        return [
            'minimum timeout boundaries' => [
                1, 1,
            ],

            'maximum timeout boundaries' => [
                45, 45,
            ],

            'canonical numeric strings' => [
                '30', '10',
            ],

            'mixed integer and string values' => [
                45, '10',
            ],

            'equal request and connection timeouts' => [
                30, 30,
            ],
        ];
    }

    #[DataProvider('invalidConfigurationsAfterCaching')]
    public function test_cached_token_does_not_bypass_configuration_validation(
        array $invalidConfiguration,
        string $expectedException
    ): void {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Authenticate and cache a valid access token.
        $this->assertSame(
            'test-access-token',
            $service->getAccessToken()
        );

        // Confirm that the token is being reused.
        $this->assertSame(
            'test-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);

        // Simulate invalid configuration after caching.
        config($invalidConfiguration);

        $caughtException = null;

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        // Configuration validation must still take place.
        $this->assertSame(
            $expectedException,
            $caughtException
        );

        // No additional authentication request should occur.
        Http::assertSentCount(1);
    }

    public static function invalidConfigurationsAfterCaching(): array
    {
        return [
            'invalid environment' => [
                [
                    'services.mpesa.environment' => 'staging',
                ],
                'Invalid M-Pesa environment.',
            ],

            'missing consumer key' => [
                [
                    'services.mpesa.consumer_key' => null,
                ],
                'M-Pesa consumer credentials are not configured.',
            ],

            'missing consumer secret' => [
                [
                    'services.mpesa.consumer_secret' => null,
                ],
                'M-Pesa consumer credentials are not configured.',
            ],

            'untrusted base URL' => [
                [
                    'services.mpesa.base_urls.sandbox' => 'https://example.com',
                ],
                'Invalid M-Pesa base URL configuration.',
            ],

            'invalid request timeout' => [
                [
                    'services.mpesa.timeout' => 46,
                ],
                'Invalid M-Pesa HTTP timeout configuration.',
            ],

            'invalid connection timeout' => [
                [
                    'services.mpesa.connect_timeout' => 31,
                ],
                'Invalid M-Pesa HTTP timeout configuration.',
            ],

            'malformed timeout configuration' => [
                [
                    'services.mpesa.timeout' => '30abc',
                ],
                'Invalid M-Pesa HTTP timeout configuration.',
            ],
        ];
    }

    public function test_does_not_authenticate_when_token_lock_is_unavailable(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        $credentialFingerprint = hash_hmac(
            'sha256',
            'sandbox:test-consumer-key',
            'test-consumer-secret'
        );

        $cacheKey = 'payments:mpesa:oauth:sandbox:'
            .$credentialFingerprint;

        $lockKey = $cacheKey.':lock';

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => '3599',
            ], 200),
        ]);

        // Simulate another process holding the authentication lock.
        $existingLock = Cache::lock($lockKey, 60);

        $this->assertTrue(
            $existingLock->get()
        );

        $service = app(MpesaAccessTokenService::class);

        try {
            $caughtException = null;

            try {
                $service->getAccessToken();
            } catch (RuntimeException $exception) {
                $caughtException = $exception->getMessage();
            }

            // Authentication must not proceed without the lock.
            $this->assertSame(
                'M-Pesa authentication is temporarily busy.',
                $caughtException
            );

            // No authentication request should have been made.
            Http::assertNothingSent();

            // No token should have been cached.
            $this->assertNull(
                Cache::get($cacheKey)
            );

            // The service must not release another process's lock.
            $competingLock = Cache::lock($lockKey, 60);

            $this->assertFalse(
                $competingLock->get()
            );
        } finally {
            $existingLock->release();
        }

        // Authentication should recover after the lock is released.
        $this->assertSame(
            'test-access-token',
            $service->getAccessToken()
        );

        Http::assertSentCount(1);
    }

    public function test_releases_token_lock_and_reuses_cached_token(): void
    {
        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.consumer_key' => 'test-consumer-key',
            'services.mpesa.consumer_secret' => 'test-consumer-secret',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
            'cache.default' => 'array',
        ]);

        $fingerprint = hash_hmac(
            'sha256',
            'sandbox:test-consumer-key',
            'test-consumer-secret'
        );

        $lockKey = 'payments:mpesa:oauth:sandbox:'
            .$fingerprint.':lock';

        Http::preventStrayRequests();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials' => Http::sequence()
                ->push([
                    'errorMessage' => 'Service unavailable',
                ], 503)
                ->push([
                    'access_token' => 'recovered-access-token',
                    'expires_in' => '3599',
                ], 200),
        ]);

        $service = app(MpesaAccessTokenService::class);

        // Simulate failed authentication.
        $caughtException = null;

        try {
            $service->getAccessToken();
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'M-Pesa authentication failed.',
            $caughtException
        );

        Http::assertSentCount(1);

        // Verify that the lock was released after failure.
        $lock = Cache::lock($lockKey, 60);

        $this->assertTrue($lock->get());

        $lock->release();

        // Verify that authentication can recover.
        $this->assertSame(
            'recovered-access-token',
            $service->getAccessToken()
        );

        // Verify that the lock was released after success.
        $lock = Cache::lock($lockKey, 60);

        $this->assertTrue($lock->get());

        try {
            // Cached tokens should remain available
            // even while another process holds the lock.
            $this->assertSame(
                'recovered-access-token',
                $service->getAccessToken()
            );

            Http::assertSentCount(2);
        } finally {
            $lock->release();
        }
    }
}
