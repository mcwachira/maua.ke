<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use DomainException;

/**
 * Establish trusted financial verification expectations.
 *
 * This policy defines supported payment configurations and
 * validates the original merchant submission context.
 *
 * It does not authenticate provider responses, perform
 * verification requests, validate payment lifecycle states
 * or authorize financial capture on its own.
 */
final class PaymentFinalizationPolicy
{
    public const MAX_VERIFICATION_AGE_SECONDS = 300;

    /**
     * Establish the expected financial verification context
     * independently of any reported financial evidence.
     *
     * @return array{
     *     provider: PaymentProvider,
     *     environment: string,
     *     business_shortcode: string,
     *     merchant_account: string,
     *     transaction_type: string,
     *     approved_source: PaymentFinancialEvidenceSource,
     *     max_verification_age_seconds: int
     * }
     */
    public function expectedContext(
        Payment $payment,
        PaymentAttempt $attempt
    ): array {
        // Never allow sandbox evidence to finalize a
        // payment in a production application.
        if (! app()->environment('local', 'testing')) {
            throw new DomainException(
                'Financial finalization is disabled in this application environment.'
            );
        }

        // Card and other provider integrations are not
        // authorized for financial finalization yet.
        if (
            $payment->provider !== PaymentProvider::Mpesa
            || $payment->method !== PaymentMethod::Mpesa
            || $attempt->provider !== PaymentProvider::Mpesa
            || $payment->currency !== 'KES'
        ) {
            throw new DomainException(
                'Unsupported financial finalization configuration.'
            );
        }

        // Production financial finalization remains disabled.
        $environment = config('services.mpesa.environment');

        if ($environment !== 'sandbox') {
            throw new DomainException(
                'Unsupported financial verification environment.'
            );
        }

        // Obtain merchant expectations from trusted
        // application configuration, not reported evidence.
        $shortcode = $this->normalizeShortcode(
            config('services.mpesa.shortcode')
        );

        $partyB = $this->normalizeShortcode(
            config('services.mpesa.party_b')
        );

        $transactionType = config(
            'services.mpesa.transaction_type'
        );

        if (! in_array(
            $transactionType,
            [
                'CustomerPayBillOnline',
                'CustomerBuyGoodsOnline',
            ],
            true
        )) {
            throw new DomainException(
                'Unsupported financial verification transaction type.'
            );
        }

        // Preserve the merchant relationship required by
        // our existing PayBill submission policy.
        if (
            $transactionType === 'CustomerPayBillOnline'
            && $shortcode !== $partyB
        ) {
            throw new DomainException(
                'Inconsistent PayBill merchant configuration.'
            );
        }

        // Require the original persisted submission context.
        $request = $attempt->request_payload;

        if (! is_array($request)) {
            throw new DomainException(
                'Original payment submission context is missing.'
            );
        }

        // Configuration changes must not silently change
        // the expected merchant of an existing payment.
        if (
            ($request['environment'] ?? null) !== $environment
            || ($request['BusinessShortCode'] ?? null) !== $shortcode
            || ($request['PartyB'] ?? null) !== $partyB
            || ($request['TransactionType'] ?? null) !== $transactionType
        ) {
            throw new DomainException(
                'Original payment merchant context does not match current configuration.'
            );
        }

        return [
            'provider' => PaymentProvider::Mpesa,
            'environment' => $environment,
            'business_shortcode' => $shortcode,
            'merchant_account' => $partyB,
            'transaction_type' => $transactionType,
            'approved_source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            'max_verification_age_seconds' => self::MAX_VERIFICATION_AGE_SECONDS,
        ];
    }

    /**
     * Normalize merchant configuration without lossy coercion.
     *
     * Preserve leading zeros when supplied as a string.
     */
    private function normalizeShortcode(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (
            ! is_string($value)
            || preg_match('/\A[0-9]{1,12}\z/', $value) !== 1
            || trim($value, '0') === ''
        ) {
            throw new DomainException(
                'Invalid financial verification merchant configuration.'
            );
        }

        return $value;
    }
}
