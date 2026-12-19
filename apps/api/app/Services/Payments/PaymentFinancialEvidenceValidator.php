<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;
use Carbon\CarbonImmutable;
use DomainException;
use InvalidArgumentException;

/**
 * Validate financial evidence against trusted payment
 * expectations before financial finalization.
 *
 * This validator does not authenticate evidence sources,
 * query external providers, acquire database locks,
 * persist records or authorize capture on its own.
 */
final class PaymentFinancialEvidenceValidator
{
    public function validate(
        PaymentFinancialEvidence $evidence,
        PaymentProvider $expectedProvider,
        string $expectedEnvironment,
        string $expectedProviderReference,
        string $expectedMerchantAccount,
        int $expectedAmountMinor,
        string $expectedCurrency,
        PaymentFinancialEvidenceSource $approvedSource,
        CarbonImmutable $attemptStartedAt,
        CarbonImmutable $asOf,
        int $maxVerificationAgeSeconds,
    ): void {
        if ($maxVerificationAgeSeconds <= 0) {
            throw new InvalidArgumentException(
                'Maximum verification age must be positive.'
            );
        }

        if ($evidence->provider !== $expectedProvider) {
            throw new DomainException(
                'Financial evidence provider mismatch.'
            );
        }

        if ($evidence->environment !== $expectedEnvironment) {
            throw new DomainException(
                'Financial evidence environment mismatch.'
            );
        }

        if (
            $evidence->providerReference
            !== $expectedProviderReference
        ) {
            throw new DomainException(
                'Financial evidence provider reference mismatch.'
            );
        }

        if ($evidence->merchantAccount !== $expectedMerchantAccount) {
            throw new DomainException(
                'Financial evidence merchant account mismatch.'
            );
        }

        if ($evidence->amountMinor !== $expectedAmountMinor) {
            throw new DomainException(
                'Financial evidence amount mismatch.'
            );
        }

        if ($evidence->currency !== $expectedCurrency) {
            throw new DomainException(
                'Financial evidence currency mismatch.'
            );
        }

        if ($evidence->status !== PaymentVerificationStatus::Paid) {
            throw new DomainException(
                'Financial evidence does not establish a paid outcome.'
            );
        }

        if ($evidence->source !== $approvedSource) {
            throw new DomainException(
                'Financial evidence source is not approved.'
            );
        }

        if ($evidence->paidAt->lessThan($attemptStartedAt)) {
            throw new DomainException(
                'Payment timestamp predates the payment attempt.'
            );
        }

        if ($evidence->verifiedAt->greaterThan($asOf)) {
            throw new DomainException(
                'Financial verification timestamp is in the future.'
            );
        }

        if (
            $evidence->verifiedAt->lessThan(
                $asOf->subSeconds($maxVerificationAgeSeconds)
            )
        ) {
            throw new DomainException(
                'Financial evidence verification is too old.'
            );
        }
    }
}
