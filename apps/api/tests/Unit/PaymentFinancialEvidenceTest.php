<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;
use App\Services\Payments\PaymentFinancialEvidenceValidator;
use Carbon\CarbonImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentFinancialEvidenceTest extends TestCase
{
    /**
     * Synthetic evidence for unit testing only.
     */
    private function evidenceArguments(): array
    {
        return [
            'provider' => PaymentProvider::Mpesa,
            'environment' => 'sandbox',
            'providerReference' => 'ws_CO_TEST123',
            'providerTransactionReference' => 'TEST123ABC',
            'merchantAccount' => '174379',
            'amountMinor' => 400000,
            'currency' => 'KES',
            'status' => PaymentVerificationStatus::Paid,
            'source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            'paidAt' => CarbonImmutable::parse(
                '2026-12-15 10:00:10',
                'UTC'
            ),
            'verifiedAt' => CarbonImmutable::parse(
                '2026-12-15 10:00:30',
                'UTC'
            ),
        ];
    }

    private function validationArguments(): array
    {
        return [
            'expectedProvider' => PaymentProvider::Mpesa,
            'expectedEnvironment' => 'sandbox',
            'expectedProviderReference' => 'ws_CO_TEST123',
            'expectedMerchantAccount' => '174379',
            'expectedAmountMinor' => 400000,
            'expectedCurrency' => 'KES',
            'approvedSource' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            'attemptStartedAt' => CarbonImmutable::parse(
                '2026-12-15 10:00:00',
                'UTC'
            ),
            'asOf' => CarbonImmutable::parse(
                '2026-12-15 10:01:00',
                'UTC'
            ),
            'maxVerificationAgeSeconds' => 120,
        ];
    }

    public function test_accepts_matching_mpesa_evidence(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $validator = new PaymentFinancialEvidenceValidator;

        $validator->validate(
            $evidence,
            ...$this->validationArguments()
        );

        $this->assertSame(
            PaymentProvider::Mpesa,
            $evidence->provider
        );

        $this->assertSame(
            'sandbox',
            $evidence->environment
        );

        $this->assertSame(
            'ws_CO_TEST123',
            $evidence->providerReference
        );

        $this->assertSame(
            'TEST123ABC',
            $evidence->providerTransactionReference
        );

        $this->assertSame(
            '174379',
            $evidence->merchantAccount
        );

        $this->assertSame(400000, $evidence->amountMinor);

        $this->assertSame('KES', $evidence->currency);

        $this->assertSame(
            PaymentVerificationStatus::Paid,
            $evidence->status
        );

        $this->assertSame(
            PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            $evidence->source
        );
    }

    public function test_supports_other_payment_providers(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...array_replace(
                $this->evidenceArguments(),
                [
                    'provider' => PaymentProvider::Paystack,
                    'environment' => 'production',
                    'providerReference' => 'CARD_TEST123',
                    'providerTransactionReference' => 'CARD_TEST123',
                    'merchantAccount' => 'merchant-test-123',
                    'amountMinor' => 400050,
                    'source' => PaymentFinancialEvidenceSource::AuthenticatedMerchantStatement,
                ]
            )
        );

        $validator = new PaymentFinancialEvidenceValidator;

        $validator->validate(
            $evidence,
            ...array_replace(
                $this->validationArguments(),
                [
                    'expectedProvider' => PaymentProvider::Paystack,
                    'expectedEnvironment' => 'production',
                    'expectedProviderReference' => 'CARD_TEST123',
                    'expectedMerchantAccount' => 'merchant-test-123',
                    'expectedAmountMinor' => 400050,
                    'approvedSource' => PaymentFinancialEvidenceSource::AuthenticatedMerchantStatement,
                ]
            )
        );

        $this->assertSame(
            PaymentProvider::Paystack,
            $evidence->provider
        );

        $this->assertSame(400050, $evidence->amountMinor);

        $this->assertSame(
            $evidence->providerReference,
            $evidence->providerTransactionReference
        );
    }

    public static function invalidEvidenceStructures(): array
    {
        return [
            'unsupported environment' => [
                'environment',
                'development',
                'Invalid financial evidence environment.',
            ],

            'missing provider reference' => [
                'providerReference',
                '',
                'Invalid provider reference.',
            ],

            'invalid provider reference' => [
                'providerReference',
                'invalid reference!',
                'Invalid provider reference.',
            ],

            'missing financial transaction reference' => [
                'providerTransactionReference',
                '',
                'Invalid provider transaction reference.',
            ],

            'oversized financial transaction reference' => [
                'providerTransactionReference',
                str_repeat('A', 151),
                'Invalid provider transaction reference.',
            ],

            'invalid merchant account reference' => [
                'merchantAccount',
                'merchant account',
                'Invalid merchant account reference.',
            ],

            'zero amount' => [
                'amountMinor',
                0,
                'Financial evidence amount must be positive.',
            ],

            'negative amount' => [
                'amountMinor',
                -1000,
                'Financial evidence amount must be positive.',
            ],

            'lowercase currency' => [
                'currency',
                'kes',
                'Invalid financial evidence currency.',
            ],

            'invalid currency length' => [
                'currency',
                'KESH',
                'Invalid financial evidence currency.',
            ],
        ];
    }

    #[DataProvider('invalidEvidenceStructures')]
    public function test_rejects_invalid_evidence_structure(
        string $field,
        mixed $value,
        string $expectedMessage
    ): void {
        $arguments = $this->evidenceArguments();

        $arguments[$field] = $value;

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage($expectedMessage);

        new PaymentFinancialEvidence(...$arguments);
    }

    public function test_rejects_payment_after_verification(): void
    {
        $arguments = $this->evidenceArguments();

        $arguments['paidAt'] = CarbonImmutable::parse(
            '2026-12-15 10:00:31',
            'UTC'
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Payment timestamp cannot be later than verification.'
        );

        new PaymentFinancialEvidence(...$arguments);
    }

    public static function mismatchedExpectations(): array
    {
        return [
            'provider mismatch' => [
                'expectedProvider',
                PaymentProvider::Paystack,
                'Financial evidence provider mismatch.',
            ],

            'environment mismatch' => [
                'expectedEnvironment',
                'production',
                'Financial evidence environment mismatch.',
            ],

            'provider reference mismatch' => [
                'expectedProviderReference',
                'ws_CO_DIFFERENT',
                'Financial evidence provider reference mismatch.',
            ],

            'merchant mismatch' => [
                'expectedMerchantAccount',
                '600123',
                'Financial evidence merchant account mismatch.',
            ],

            'amount mismatch' => [
                'expectedAmountMinor',
                400001,
                'Financial evidence amount mismatch.',
            ],

            'currency mismatch' => [
                'expectedCurrency',
                'USD',
                'Financial evidence currency mismatch.',
            ],

            'unapproved source' => [
                'approvedSource',
                PaymentFinancialEvidenceSource::AuthenticatedMerchantStatement,
                'Financial evidence source is not approved.',
            ],
        ];
    }

    #[DataProvider('mismatchedExpectations')]
    public function test_rejects_mismatched_financial_expectations(
        string $field,
        mixed $value,
        string $expectedMessage
    ): void {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments[$field] = $value;

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage($expectedMessage);

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );
    }

    public function test_rejects_unknown_payment_outcome(): void
    {
        $arguments = $this->evidenceArguments();

        $arguments['status'] =
            PaymentVerificationStatus::Unknown;

        $evidence = new PaymentFinancialEvidence(
            ...$arguments
        );

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Financial evidence does not establish a paid outcome.'
        );

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$this->validationArguments()
        );
    }

    public function test_rejects_payment_before_attempt_started(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments['attemptStartedAt'] =
            CarbonImmutable::parse(
                '2026-12-15 10:00:11',
                'UTC'
            );

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Payment timestamp predates the payment attempt.'
        );

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );
    }

    public function test_rejects_future_verification_timestamp(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments['asOf'] = CarbonImmutable::parse(
            '2026-12-15 10:00:20',
            'UTC'
        );

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Financial verification timestamp is in the future.'
        );

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );
    }

    public function test_rejects_stale_financial_evidence(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments['maxVerificationAgeSeconds'] = 29;

        $this->expectException(DomainException::class);

        $this->expectExceptionMessage(
            'Financial evidence verification is too old.'
        );

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );
    }

    public function test_accepts_exact_verification_age_boundary(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments['maxVerificationAgeSeconds'] = 30;

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );

        $this->assertSame(
            PaymentVerificationStatus::Paid,
            $evidence->status
        );
    }

    public function test_rejects_invalid_verification_age_policy(): void
    {
        $evidence = new PaymentFinancialEvidence(
            ...$this->evidenceArguments()
        );

        $arguments = $this->validationArguments();

        $arguments['maxVerificationAgeSeconds'] = 0;

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Maximum verification age must be positive.'
        );

        (new PaymentFinancialEvidenceValidator)->validate(
            $evidence,
            ...$arguments
        );
    }
}
