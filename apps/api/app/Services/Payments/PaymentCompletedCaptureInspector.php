<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use TypeError;
use ValueError;

/**
 * Inspect existing financial captures without initiating
 * payment requests or modifying financial records.
 */
final class PaymentCompletedCaptureInspector
{
    public function __construct(
        private readonly PaymentFinalizationEligibility $eligibility,
        private readonly PaymentFinancialEvidenceValidator $validator,
    ) {}

    /**
     * Return false when no capture exists.
     *
     * Return true only when the completed financial
     * lifecycle and historical evidence remain consistent.
     *
     * Inconsistent captures require manual review.
     */
    public function hasConsistentCapture(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        array $context,
        CarbonImmutable $asOf,
        ?PaymentFinancialEvidence $incoming = null
    ): bool {
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'Completed capture inspection requires a database transaction.'
            );
        }

        $capture = $payment->transactions()
            ->where(
                'type',
                PaymentTransactionType::Captured->value
            )
            ->lockForUpdate()
            ->first();

        if ($capture === null) {
            return false;
        }

        $this->eligibility->assertFinalized(
            $order,
            $payment,
            $attempt,
            $asOf
        );

        $stored = $capture->captureEvidence()
            ->lockForUpdate()
            ->first();

        // Legacy captures cannot automatically qualify as
        // independently verified financial finalizations.
        if ($stored === null) {
            throw new DomainException(
                'Captured payment has no financial evidence.'
            );
        }

        try {
            $recordedAt = $stored->created_at;

            $updatedAt = $stored->updated_at;

            $paidAt = $stored->paid_at;

            $verifiedAt = $stored->verified_at;

            if (
                ! $recordedAt instanceof CarbonImmutable
                || ! $updatedAt instanceof CarbonImmutable
                || ! $paidAt instanceof CarbonImmutable
                || ! $verifiedAt instanceof CarbonImmutable
            ) {
                throw new DomainException(
                    'Recorded financial evidence timestamps are missing.'
                );
            }

            $historical = new PaymentFinancialEvidence(
                provider: $stored->provider,
                environment: $stored->environment,
                providerReference: $stored->provider_reference,
                providerTransactionReference: $stored->provider_transaction_reference,
                merchantAccount: $stored->merchant_account,
                amountMinor: $stored->amount_minor,
                currency: $stored->currency,
                status: PaymentVerificationStatus::Paid,
                source: $stored->source,
                paidAt: $paidAt,
                verifiedAt: $verifiedAt,
            );
        } catch (InvalidArgumentException|ValueError|TypeError) {
            throw new DomainException(
                'Recorded financial evidence is malformed.'
            );
        }

        // The evidence must remain consistent with the
        // original atomic financial persistence operation.
        if (
            $recordedAt->greaterThan($asOf)
            || ! $updatedAt->equalTo($recordedAt)
            || ! $attempt->completed_at->equalTo(
                $recordedAt->utc()->startOfSecond()
            )
            || ! $payment->paid_at->equalTo(
                $historical->paidAt->utc()->startOfSecond()
            )
            || (
                $payment->expires_at !== null
                && $payment->expires_at->lessThanOrEqualTo($recordedAt)
            )
        ) {
            throw new DomainException(
                'Historical financial finalization timestamps are inconsistent.'
            );
        }

        // Apply evidence freshness at the original moment
        // of financial finalization, not at the current time.
        $this->validateEvidence(
            $historical,
            $payment,
            $attempt,
            $context,
            $recordedAt
        );

        if ($incoming !== null) {
            // Another worker may have finalized this attempt
            // while the current verification was in progress.
            $this->validateEvidence(
                $incoming,
                $payment,
                $attempt,
                $context,
                $asOf
            );

            if (
                $incoming->providerTransactionReference
                    !== $historical->providerTransactionReference
                || ! $incoming->paidAt->equalTo(
                    $historical->paidAt
                )
            ) {
                throw new DomainException(
                    'Incoming financial evidence conflicts with an existing capture.'
                );
            }
        }

        return true;
    }

    private function validateEvidence(
        PaymentFinancialEvidence $evidence,
        Payment $payment,
        PaymentAttempt $attempt,
        array $context,
        CarbonImmutable $asOf
    ): void {
        $this->validator->validate(
            evidence: $evidence,
            expectedProvider: $context['provider'],
            expectedEnvironment: $context['environment'],
            expectedProviderReference: $attempt->provider_reference,
            expectedMerchantAccount: $context['merchant_account'],
            expectedAmountMinor: $payment->amount_minor,
            expectedCurrency: $payment->currency,
            approvedSource: $context['approved_source'],
            attemptStartedAt: CarbonImmutable::instance(
                $attempt->started_at
            ),
            asOf: $asOf,
            maxVerificationAgeSeconds: $context['max_verification_age_seconds'],
        );
    }
}
