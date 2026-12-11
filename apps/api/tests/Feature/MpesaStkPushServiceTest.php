<?php

namespace Tests\Feature;

use App\Services\Payments\Mpesa\MpesaAccessTokenService;
use App\Services\Payments\Mpesa\MpesaStkPushService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MpesaStkPushServiceTest extends TestCase
{
    private const ENDPOINT =
        'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',

            'services.mpesa.shortcode' => '174379',
            'services.mpesa.party_b' => '174379',
            'services.mpesa.transaction_type' => 'CustomerPayBillOnline',

            'services.mpesa.passkey' => 'test-passkey',

            'services.mpesa.callback_url' => 'https://example.com/api/payments/mpesa/callback',

            'services.mpesa.base_urls.sandbox' => 'https://sandbox.safaricom.co.ke',

            'services.mpesa.timeout' => 30,
            'services.mpesa.connect_timeout' => 10,
        ]);

        Http::preventStrayRequests();
    }

    #[DataProvider('validPhoneNumbers')]
    public function test_sends_valid_authenticated_stk_push(
        string $phoneNumber,
        string $expectedPhoneNumber
    ): void {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            self::ENDPOINT => Http::response([
                'MerchantRequestID' => 'merchant-test-123',
                'CheckoutRequestID' => 'ws_CO_test123456',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Accepted',
                'CustomerMessage' => 'Request accepted',
            ], 200),
        ]);

        $result = app(MpesaStkPushService::class)->initiate(
            $phoneNumber,
            400000,
            'ORDER123'
        );

        $this->assertSame([
            'MerchantRequestID' => 'merchant-test-123',
            'CheckoutRequestID' => 'ws_CO_test123456',
            'ResponseCode' => '0',
        ], $result);

        Http::assertSent(
            function (Request $request) use ($expectedPhoneNumber) {
                $timestamp = $request['Timestamp'];

                return $request->method() === 'POST'
                    && $request->url() === self::ENDPOINT
                    && $request->hasHeader(
                        'Authorization',
                        'Bearer test-access-token'
                    )
                    && $request['BusinessShortCode'] === '174379'
                    && $request['PartyB'] === '174379'
                    && $request['TransactionType'] ===
                    'CustomerPayBillOnline'
                    && $request['Amount'] === 4000
                    && $request['PartyA'] === $expectedPhoneNumber
                    && $request['PhoneNumber'] === $expectedPhoneNumber
                    && $request['AccountReference'] === 'ORDER123'
                    && $request['TransactionDesc'] === 'Maua order'
                    && $request['CallBackURL'] ===
                    'https://example.com/api/payments/mpesa/callback'
                    && is_string($timestamp)
                    && preg_match(
                        '/\A[0-9]{14}\z/',
                        $timestamp
                    ) === 1
                    && $request['Password'] === base64_encode(
                        '174379'.'test-passkey'.$timestamp
                    );
            }
        );

        Http::assertSentCount(1);
    }

    public static function validPhoneNumbers(): array
    {
        return [
            'local mobile number' => [
                '0712345678',
                '254712345678',
            ],

            'international number' => [
                '254712345678',
                '254712345678',
            ],

            'international number with plus' => [
                '+254712345678',
                '254712345678',
            ],

            'local 01 mobile number' => [
                '0112345678',
                '254112345678',
            ],
        ];
    }

    #[DataProvider('invalidPaymentInputs')]
    public function test_rejects_invalid_payment_input(
        string $phoneNumber,
        mixed $amountMinor,
        string $accountReference,
        string $expectedMessage
    ): void {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                $phoneNumber,
                $amountMinor,
                $accountReference
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            $expectedMessage,
            $caughtException
        );

        Http::assertNothingSent();
    }

    public static function invalidPaymentInputs(): array
    {
        return [
            'invalid phone number' => [
                '12345',
                400000,
                'ORDER123',
                'Invalid Kenyan mobile phone number.',
            ],

            'zero amount' => [
                '0712345678',
                0,
                'ORDER123',
                'M-Pesa requires a positive whole-shilling amount.',
            ],

            'negative amount' => [
                '0712345678',
                -100,
                'ORDER123',
                'M-Pesa requires a positive whole-shilling amount.',
            ],

            'fractional shilling amount' => [
                '0712345678',
                400050,
                'ORDER123',
                'M-Pesa requires a positive whole-shilling amount.',
            ],

            'numeric string amount' => [
                '0712345678',
                '400000',
                'ORDER123',
                'M-Pesa requires a positive whole-shilling amount.',
            ],

            'account reference too long' => [
                '0712345678',
                400000,
                'ORDER123456789',
                'Invalid M-Pesa account reference.',
            ],
        ];
    }

    #[DataProvider('ambiguousProviderResponses')]
    public function test_does_not_retry_ambiguous_provider_response(
        mixed $body,
        int $httpStatus
    ): void {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            self::ENDPOINT => Http::response(
                $body,
                $httpStatus
            ),
        ]);

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                '0712345678',
                400000,
                'ORDER123'
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'M-Pesa STK Push outcome is unknown.',
            $caughtException
        );

        Http::assertSentCount(1);
    }

    public static function ambiguousProviderResponses(): array
    {
        return [
            'missing checkout identifier' => [
                [
                    'ResponseCode' => '0',
                    'MerchantRequestID' => 'merchant-test-123',
                ],
                200,
            ],

            'malformed response code' => [
                [
                    'ResponseCode' => false,
                    'MerchantRequestID' => 'merchant-test-123',
                    'CheckoutRequestID' => 'ws_CO_test123456',
                ],
                200,
            ],

            'provider error' => [
                [
                    'errorCode' => '500.001.1001',
                    'errorMessage' => 'Unexpected error',
                ],
                200,
            ],

            'server unavailable' => [
                ['errorMessage' => 'Unavailable'],
                503,
            ],

            'non JSON response' => [
                '<html>Unexpected response</html>',
                200,
            ],
        ];
    }

    public function test_handles_connection_failure_as_unknown(): void
    {
        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        $requestCount = 0;

        Http::fake(
            function (Request $request) use (&$requestCount) {
                $requestCount++;

                throw new ConnectionException(
                    'Sensitive network diagnostic information.'
                );
            }
        );

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                '0712345678',
                400000,
                'ORDER123'
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(
            RuntimeException::class,
            $caughtException
        );

        $this->assertSame(
            'M-Pesa STK Push outcome is unknown.',
            $caughtException->getMessage()
        );

        $this->assertNull(
            $caughtException->getPrevious()
        );

        $this->assertSame(1, $requestCount);
    }

    public function test_prevents_production_payment_initiation(): void
    {
        config([
            'services.mpesa.environment' => 'production',
        ]);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                '0712345678',
                400000,
                'ORDER123'
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'M-Pesa STK Push currently requires sandbox mode.',
            $caughtException
        );

        Http::assertNothingSent();
    }

    public function test_rejects_insecure_callback_url(): void
    {
        config([
            'services.mpesa.callback_url' => 'http://example.com/callback',
        ]);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                '0712345678',
                400000,
                'ORDER123'
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            'Invalid M-Pesa callback URL configuration.',
            $caughtException
        );

        Http::assertNothingSent();
    }

    public function test_sends_buy_goods_request_to_configured_till(): void
    {
        config([
            'services.mpesa.shortcode' => '600123',
            'services.mpesa.party_b' => '700456',
            'services.mpesa.transaction_type' => 'CustomerBuyGoodsOnline',
        ]);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldReceive('getAccessToken')
            ->once()
            ->andReturn('test-access-token');

        Http::fake([
            self::ENDPOINT => Http::response([
                'MerchantRequestID' => 'merchant-test-123',
                'CheckoutRequestID' => 'ws_CO_test123456',
                'ResponseCode' => '0',
            ], 200),
        ]);

        $result = app(MpesaStkPushService::class)->initiate(
            '0712345678',
            400000,
            'ORDER123'
        );

        $this->assertSame([
            'MerchantRequestID' => 'merchant-test-123',
            'CheckoutRequestID' => 'ws_CO_test123456',
            'ResponseCode' => '0',
        ], $result);

        Http::assertSent(function (Request $request) {
            $timestamp = $request['Timestamp'];

            return $request->method() === 'POST'
                && $request->url() === self::ENDPOINT
                && $request->hasHeader(
                    'Authorization',
                    'Bearer test-access-token'
                )
                && $request['BusinessShortCode'] === '600123'
                && $request['PartyB'] === '700456'
                && $request['TransactionType'] === 'CustomerBuyGoodsOnline'
                && $request['Amount'] === 4000
                && $request['PartyA'] === '254712345678'
                && $request['PhoneNumber'] === '254712345678'
                && $request['Password'] === base64_encode(
                    '600123'.'test-passkey'.$timestamp
                );
        });

        Http::assertSentCount(1);
    }

    #[DataProvider('invalidMerchantConfigurations')]
    public function test_rejects_invalid_merchant_configuration(
        array $configuration,
        string $expectedMessage
    ): void {
        config($configuration);

        $this->mock(MpesaAccessTokenService::class)
            ->shouldNotReceive('getAccessToken');

        Http::fake();

        $caughtException = null;

        try {
            app(MpesaStkPushService::class)->initiate(
                '0712345678',
                400000,
                'ORDER123'
            );
        } catch (RuntimeException $exception) {
            $caughtException = $exception->getMessage();
        }

        $this->assertSame(
            $expectedMessage,
            $caughtException
        );

        Http::assertNothingSent();
    }

    public static function invalidMerchantConfigurations(): array
    {
        return [
            'missing transaction type' => [
                [
                    'services.mpesa.transaction_type' => null,
                ],
                'Invalid M-Pesa transaction type configuration.',
            ],

            'unsupported transaction type' => [
                [
                    'services.mpesa.transaction_type' => 'InvalidType',
                ],
                'Invalid M-Pesa transaction type configuration.',
            ],

            'missing receiving merchant' => [
                [
                    'services.mpesa.party_b' => null,
                ],
                'Invalid M-Pesa receiving merchant configuration.',
            ],

            'non-numeric receiving merchant' => [
                [
                    'services.mpesa.party_b' => 'invalid',
                ],
                'Invalid M-Pesa receiving merchant configuration.',
            ],

            'zero receiving merchant' => [
                [
                    'services.mpesa.party_b' => '000000',
                ],
                'Invalid M-Pesa receiving merchant configuration.',
            ],

            'mismatched PayBill destination' => [
                [
                    'services.mpesa.party_b' => '700456',
                ],
                'M-Pesa PayBill shortcode and receiving merchant must match.',
            ],
        ];
    }
}
