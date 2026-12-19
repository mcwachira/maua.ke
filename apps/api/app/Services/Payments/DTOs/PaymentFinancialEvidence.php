<?php

declare(strict_types=1);

namespace App\Services\Payments\DTOs;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Normalized financial evidence obtained by a trusted
 * server-side provider verification implementation.
 *
 * Constructing this object does not establish authenticity
 * or authorize a financial capture.
 */
final readonly class PaymentFinancialEvidence
{
    public function __construct(
        public PaymentProvider $provider,
        public string $environment,
        public string $providerReference,
        public string $providerTransactionReference,
        public string $merchantAccount,
        public int $amountMinor,
        public string $currency,
        public PaymentVerificationStatus $status,
        public PaymentFinancialEvidenceSource $source,
        public CarbonImmutable $paidAt,
        public CarbonImmutable $verifiedAt,
    ) {
        if (! in_array(
            $this->environment,
            ['sandbox', 'production'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid financial evidence environment.'
            );
        }

        if (! self::validReference($this->providerReference)) {
            throw new InvalidArgumentException(
                'Invalid provider reference.'
            );
        }

        if (
            ! self::validReference(
                $this->providerTransactionReference
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid provider transaction reference.'
            );
        }

        if (! self::validReference($this->merchantAccount)) {
            throw new InvalidArgumentException(
                'Invalid merchant account reference.'
            );
        }

        if ($this->amountMinor <= 0) {
            throw new InvalidArgumentException(
                'Financial evidence amount must be positive.'
            );
        }

        if (
            preg_match(
                '/\A[A-Z]{3}\z/',
                $this->currency
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid financial evidence currency.'
            );
        }

        if ($this->paidAt->greaterThan($this->verifiedAt)) {
            throw new InvalidArgumentException(
                'Payment timestamp cannot be later than verification.'
            );
        }
    }

    /**
     * Validate a normalized internal reference format.
     *
     * Provider-specific identity validation remains the
     * responsibility of the trusted evidence provider.
     */
    private static function validReference(string $value): bool
    {
        return preg_match(
            '/\A[A-Za-z0-9._:-]{1,150}\z/',
            $value
        ) === 1;
    }
}
