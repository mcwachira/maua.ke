<?php

namespace Tests\Feature;

use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use App\Services\Payments\Mpesa\MpesaAccessTokenService;
use App\Services\Payments\Mpesa\MpesaProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MpesaProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.passkey' => 'test-passkey',
            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',
            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
        ]);

        Http::preventStrayRequests();
    }

    public function test_identifies_as_mpesa_provider(): void
    {
        $provider = app(MpesaProvider::class);

        $this->assertSame(
            PaymentProvider::Mpesa,
            $provider->provider()
        );
    }

    public function test_sends_correct_authenticated_stk_query(): void
    {
        $reference = 'ws_CO_test123456';

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'MerchantRequestID' => 'test-merchant-request',
                'CheckoutRequestID' => $reference,
                'ResultCode' => '0',
                'ResultDesc' => 'Success',
            ], 200),
        ]);

        $provider = app(MpesaProvider::class);

        $result = $provider->verifyPayment($reference);

        $this->assertSame(
            PaymentProvider::Mpesa,
            $result->provider
        );

        $this->assertSame(
            $reference,
            $result->providerReference
        );

        $this->assertSame(
            PaymentVerificationStatus::Paid,
            $result->status
        );

        $this->assertSame('0', $result->resultCode);

        Http::assertSent(function (Request $request) use ($reference) {
            $timestamp = $request['Timestamp'];

            return $request->method() === 'POST'
                && $request->url() ===
                'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query'
                && $request->hasHeader(
                    'Authorization',
                    'Bearer test-access-token'
                )
                && $request['BusinessShortCode'] === '174379'
                && $request['CheckoutRequestID'] === $reference
                && is_string($timestamp)
                && preg_match('/\A[0-9]{14}\z/', $timestamp) === 1
                && $request['Password'] === base64_encode(
                    '174379'.'test-passkey'.$timestamp
                );
        });

        Http::assertSentCount(1);

        $this->assertSame([
            'CheckoutRequestID' => $reference,
            'ResponseCode' => '0',
            'ResultCode' => '0',
        ], $result->payload);
    }

    #[DataProvider('queryResponses')]
    public function test_interprets_query_responses_conservatively(
        array $changes,
        PaymentVerificationStatus $expectedStatus
    ): void {
        $reference = 'ws_CO_test123456';

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        $response = array_replace([
            'ResponseCode' => '0',
            'CheckoutRequestID' => $reference,
            'ResultCode' => '0',
        ], $changes);

        Http::fake([
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response($response, 200),
        ]);

        $result = app(MpesaProvider::class)
            ->verifyPayment($reference);

        $this->assertSame(
            $expectedStatus,
            $result->status
        );

        Http::assertSentCount(1);
    }

    public static function queryResponses(): array
    {
        return [
            'integer success code' => [
                ['ResultCode' => 0],
                PaymentVerificationStatus::Paid,
            ],

            'reported cancellation' => [
                ['ResultCode' => '1032'],
                PaymentVerificationStatus::Unknown,
            ],

            'unrecognized outcome' => [
                ['ResultCode' => '9999'],
                PaymentVerificationStatus::Unknown,
            ],

            'null result code' => [
                ['ResultCode' => null],
                PaymentVerificationStatus::Unknown,
            ],

            'boolean result code' => [
                ['ResultCode' => false],
                PaymentVerificationStatus::Unknown,
            ],

            'malformed result code' => [
                ['ResultCode' => '00'],
                PaymentVerificationStatus::Unknown,
            ],

            'mismatched reference' => [
                ['CheckoutRequestID' => 'ws_CO_different'],
                PaymentVerificationStatus::Unknown,
            ],

            'unsuccessful response code' => [
                ['ResponseCode' => '1'],
                PaymentVerificationStatus::Unknown,
            ],

            'provider error response' => [
                ['errorCode' => '500.001.1001'],
                PaymentVerificationStatus::Unknown,
            ],
        ];
    }

    public function test_rejects_invalid_reference_before_authentication(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'Invalid M-Pesa checkout request reference.'
        );

        app(MpesaProvider::class)->verifyPayment('');
    }

    public function test_handles_unsuccessful_verification_request(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'errorMessage' => 'Provider unavailable',
            ], 503),
        ]);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            'M-Pesa payment verification request failed.'
        );

        app(MpesaProvider::class)
            ->verifyPayment('ws_CO_test123456');
    }

    public function test_uses_production_stk_query_endpoint(): void
    {
        config([
            'services.mpesa.environment' => 'production',
            'services.mpesa.base_urls.production' => 'https://api.safaricom.co.ke',
        ]);

        $reference = 'ws_CO_test123456';

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => $reference,
                'ResultCode' => '0',
            ], 200),
        ]);

        $result = app(MpesaProvider::class)
            ->verifyPayment($reference);

        $this->assertSame(
            PaymentVerificationStatus::Paid,
            $result->status
        );

        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() ===
                'https://api.safaricom.co.ke/mpesa/stkpushquery/v1/query'
                && $request->hasHeader(
                    'Authorization',
                    'Bearer test-access-token'
                );
        });

        Http::assertSentCount(1);
    }

    public function test_handles_verification_connection_failure(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake(function (Request $request) {
            throw new ConnectionException(
                'Sensitive network diagnostic information.'
            );
        });

        $caughtException = null;

        try {
            app(MpesaProvider::class)
                ->verifyPayment('ws_CO_test123456');
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(
            RuntimeException::class,
            $caughtException
        );

        $this->assertSame(
            'Unable to connect to the M-Pesa verification service.',
            $caughtException->getMessage()
        );

        $this->assertNull(
            $caughtException->getPrevious()
        );
    }

    #[DataProvider('invalidBusinessConfigurations')]
    public function test_rejects_invalid_business_configuration(
        array $configuration,
        string $expectedMessage
    ): void {
        config($configuration);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaProvider::class)
                ->verifyPayment('ws_CO_test123456');
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            $expectedMessage,
            $caughtException
        );

        Http::assertNothingSent();
    }

    public static function invalidBusinessConfigurations(): array
    {
        return [
            'missing business shortcode' => [
                [
                    'services.mpesa.shortcode' => null,
                ],
                'Invalid M-Pesa business shortcode.',
            ],

            'invalid business shortcode' => [
                [
                    'services.mpesa.shortcode' => 'invalid',
                ],
                'Invalid M-Pesa business shortcode.',
            ],

            'missing passkey' => [
                [
                    'services.mpesa.passkey' => null,
                ],
                'Invalid M-Pesa passkey configuration.',
            ],

            'untrusted endpoint' => [
                [
                    'services.mpesa.base_urls.sandbox' => 'https://example.com',
                ],
                'Invalid M-Pesa base URL configuration.',
            ],
        ];
    }

    public function test_treats_non_json_response_as_unknown(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response(
                '<html>Unexpected response</html>',
                200,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $result = app(MpesaProvider::class)
            ->verifyPayment('ws_CO_test123456');

        $this->assertSame(
            PaymentVerificationStatus::Unknown,
            $result->status
        );

        $this->assertNull($result->resultCode);

        $this->assertSame([], $result->payload);

        Http::assertSentCount(1);
    }

    public function test_does_not_query_when_authentication_fails(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'M-Pesa authentication failed.'
                )
            );

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaProvider::class)
                ->verifyPayment('ws_CO_test123456');
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'M-Pesa authentication failed.',
            $caughtException
        );

        Http::assertNothingSent();
    }
}
