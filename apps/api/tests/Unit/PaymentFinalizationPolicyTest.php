<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentFinalizationPolicy;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentFinalizationPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.party_b' => '174379',
            'services.mpesa.transaction_type' => 'CustomerPayBillOnline',
        ]);
    }

    private function createPayment(
        array $overrides = []
    ): Payment {
        return new Payment(array_replace([
            'provider' => PaymentProvider::Mpesa,
            'method' => PaymentMethod::Mpesa,
            'currency' => 'KES',
            'amount_minor' => 400000,
        ], $overrides));
    }

    private function createAttempt(
        array $overrides = [],
        array $requestOverrides = []
    ): PaymentAttempt {
        return new PaymentAttempt(array_replace([
            'provider' => PaymentProvider::Mpesa,
            'amount_minor' => 400000,
            'request_payload' => array_replace([
                'environment' => 'sandbox',
                'BusinessShortCode' => '174379',
                'PartyB' => '174379',
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => 4000,
                'AccountReference' => 'A1',
            ], $requestOverrides),
        ], $overrides));
    }

    public function test_accepts_matching_sandbox_paybill_context(): void
    {
        $context = (new PaymentFinalizationPolicy)->expectedContext(
            $this->createPayment(),
            $this->createAttempt()
        );

        $this->assertSame([
            'provider' => PaymentProvider::Mpesa,
            'environment' => 'sandbox',
            'business_shortcode' => '174379',
            'merchant_account' => '174379',
            'transaction_type' => 'CustomerPayBillOnline',
            'approved_source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            'max_verification_age_seconds' => 300,
        ], $context);
    }

    public function test_supports_distinct_buy_goods_receiving_account(): void
    {
        config([
            'services.mpesa.party_b' => '600123',
            'services.mpesa.transaction_type' => 'CustomerBuyGoodsOnline',
        ]);

        $attempt = $this->createAttempt(
            requestOverrides: [
                'PartyB' => '600123',
                'TransactionType' => 'CustomerBuyGoodsOnline',
            ]
        );

        $context = (new PaymentFinalizationPolicy)->expectedContext(
            $this->createPayment(),
            $attempt
        );

        $this->assertSame(
            '174379',
            $context['business_shortcode']
        );

        $this->assertSame(
            '600123',
            $context['merchant_account']
        );

        $this->assertSame(
            'CustomerBuyGoodsOnline',
            $context['transaction_type']
        );
    }

    public function test_normalizes_integer_configured_shortcodes(): void
    {
        config([
            'services.mpesa.shortcode' => 174379,
            'services.mpesa.party_b' => 174379,
        ]);

        $context = (new PaymentFinalizationPolicy)->expectedContext(
            $this->createPayment(),
            $this->createAttempt()
        );

        $this->assertSame(
            '174379',
            $context['business_shortcode']
        );

        $this->assertSame(
            '174379',
            $context['merchant_account']
        );
    }

    public function test_rejects_sandbox_finalization_in_production_application(): void
    {
        $this->app->instance('env', 'production');

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Financial finalization is disabled in this application environment.'
        );

        (new PaymentFinalizationPolicy)->expectedContext(
            $this->createPayment(),
            $this->createAttempt()
        );
    }

    public static function invalidContexts(): array
    {
        return [
            'production provider environment' => [
                ['services.mpesa.environment' => 'production'],
                [],
                [],
                ['environment' => 'production'],
            ],

            'missing configured environment' => [
                ['services.mpesa.environment' => null],
                [],
                [],
                [],
            ],

            'different original environment' => [
                [],
                [],
                [],
                ['environment' => 'production'],
            ],

            'unsupported card method' => [
                [],
                ['method' => PaymentMethod::Card],
                [],
                [],
            ],

            'unsupported payment provider' => [
                [],
                ['provider' => PaymentProvider::Paystack],
                [],
                [],
            ],

            'unsupported attempt provider' => [
                [],
                [],
                ['provider' => PaymentProvider::Paystack],
                [],
            ],

            'unsupported currency' => [
                [],
                ['currency' => 'USD'],
                [],
                [],
            ],

            'boolean business shortcode' => [
                ['services.mpesa.shortcode' => true],
                [],
                [],
                [],
            ],

            'zero receiving merchant' => [
                ['services.mpesa.party_b' => '000'],
                [],
                [],
                [],
            ],

            'malformed receiving merchant' => [
                ['services.mpesa.party_b' => '174379 '],
                [],
                [],
                [],
            ],

            'unsupported transaction type' => [
                ['services.mpesa.transaction_type' => 'InvalidType'],
                [],
                [],
                ['TransactionType' => 'InvalidType'],
            ],

            'inconsistent paybill merchant configuration' => [
                ['services.mpesa.party_b' => '600123'],
                [],
                [],
                ['PartyB' => '600123'],
            ],

            'original business shortcode mismatch' => [
                [],
                [],
                [],
                ['BusinessShortCode' => '600123'],
            ],

            'original receiving merchant mismatch' => [
                [],
                [],
                [],
                ['PartyB' => '600123'],
            ],

            'original transaction type mismatch' => [
                [],
                [],
                [],
                ['TransactionType' => 'CustomerBuyGoodsOnline'],
            ],

            'missing original request context' => [
                [],
                [],
                ['request_payload' => null],
                [],
            ],

            'missing original receiving merchant' => [
                [],
                [],
                [],
                ['PartyB' => null],
            ],

            'noncanonical persisted shortcode' => [
                [],
                [],
                [],
                ['BusinessShortCode' => 174379],
            ],

            'missing configured receiving merchant' => [
                ['services.mpesa.party_b' => null],
                [],
                [],
                [],
            ],
        ];
    }

    #[DataProvider('invalidContexts')]
    public function test_rejects_invalid_finalization_context(
        array $configuration,
        array $paymentOverrides,
        array $attemptOverrides,
        array $requestOverrides
    ): void {
        config($configuration);

        $payment = $this->createPayment(
            $paymentOverrides
        );

        $attempt = $this->createAttempt(
            $attemptOverrides,
            $requestOverrides
        );

        $this->expectException(DomainException::class);

        (new PaymentFinalizationPolicy)->expectedContext(
            $payment,
            $attempt
        );
    }
}
