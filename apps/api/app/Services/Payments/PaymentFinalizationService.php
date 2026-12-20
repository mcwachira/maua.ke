<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentFinalizationOutcome;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentCaptureEvidence;
use App\Models\PaymentTransaction;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * Finalize an independently verified financial payment.
 *
 * This service never initiates an external payment.
 * It must only be invoked by trusted server-side workflows.
 */
final class PaymentFinalizationService
{
    public function __construct(
        private readonly PaymentFinancialEvidenceProviderRegistry $providers,
        private readonly PaymentFinalizationPolicy $policy,
        private readonly PaymentFinalizationEligibility $eligibility,
        private readonly PaymentFinancialEvidenceValidator $validator,
    ) {}

    public function finalize(
        int $attemptId
    ): PaymentFinalizationOutcome {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException(
                'Payment finalization cannot run inside a database transaction.'
            );
        }

        $this->assertUtcClock();

        try {
            // Establish a consistent financial context.
            // The locks are released before provider verification.
            $prepared = DB::transaction(
                function () use ($attemptId): array|PaymentFinalizationOutcome {
                    [$order, $payment, $attempt] =
                        $this->loadLockedContext($attemptId);

                    $context = $this->policy->expectedContext(
                        $payment,
                        $attempt
                    );

                    $asOf = CarbonImmutable::now('UTC');

                    if (
                        $this->completedCaptureInspector()
                            ->hasConsistentCapture(
                                $order,
                                $payment,
                                $attempt,
                                $context,
                                $asOf
                            )
                    ) {
                        return PaymentFinalizationOutcome::AlreadyFinalized;
                    }

                    $this->eligibility->assertEligible(
                        $order,
                        $payment,
                        $attempt,
                        $asOf
                    );

                    return [
                        $attempt,
                        $this->snapshot(
                            $order,
                            $payment,
                            $attempt,
                            $context
                        ),
                    ];
                }
            );
        } catch (DomainException|ModelNotFoundException) {
            return PaymentFinalizationOutcome::ReviewRequired;
        }

        if ($prepared instanceof PaymentFinalizationOutcome) {
            return $prepared;
        }

        [$attempt, $snapshot] = $prepared;

        // Resolve the provider using persisted financial data.
        $provider = $this->providers->resolve(
            $attempt->provider
        );

        if ($provider === null) {
            return PaymentFinalizationOutcome::VerificationUnavailable;
        }

        if ($provider->provider() !== $attempt->provider) {
            return PaymentFinalizationOutcome::ReviewRequired;
        }

        // External verification must never happen while
        // a financial database transaction is held open.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException(
                'Financial verification requires an independent database context.'
            );
        }

        $evidence = $provider->verifyFinancialEvidence(
            $attempt
        );

        if (
            $evidence === null
            || $evidence->status !== PaymentVerificationStatus::Paid
        ) {
            return PaymentFinalizationOutcome::Unresolved;
        }

        $this->assertUtcClock();

        try {
            return DB::transaction(
                function () use (
                    $attemptId,
                    $snapshot,
                    $evidence
                ): PaymentFinalizationOutcome {
                    // Reload the records, rather than trusting
                    // previously loaded or mutated model instances.
                    [$order, $payment, $attempt] =
                        $this->loadLockedContext($attemptId);

                    $context = $this->policy->expectedContext(
                        $payment,
                        $attempt
                    );

                    $asOf = CarbonImmutable::now('UTC');

                    if (
                        $this->completedCaptureInspector()
                            ->hasConsistentCapture(
                                $order,
                                $payment,
                                $attempt,
                                $context,
                                $asOf,
                                $evidence
                            )
                    ) {
                        $this->assertConcurrentCaptureContext(
                            $snapshot,
                            $this->snapshot(
                                $order,
                                $payment,
                                $attempt,
                                $context
                            )
                        );

                        return PaymentFinalizationOutcome::AlreadyFinalized;
                    }

                    $this->eligibility->assertEligible(
                        $order,
                        $payment,
                        $attempt,
                        $asOf
                    );

                    // Detect financial context changes that
                    // occurred during external verification.
                    if (
                        $this->snapshot(
                            $order,
                            $payment,
                            $attempt,
                            $context
                        ) !== $snapshot
                    ) {
                        throw new DomainException(
                            'Financial context changed during verification.'
                        );
                    }

                    // Validate independently retrieved evidence
                    // against the locked financial expectations.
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

                    // A financial transaction must not be reused
                    // to confirm another payment.
                    if (
                        PaymentCaptureEvidence::query()
                            ->where('provider', $evidence->provider->value)
                            ->where('environment', $evidence->environment)
                            ->where(
                                'provider_transaction_reference',
                                $evidence->providerTransactionReference
                            )
                            ->exists()
                    ) {
                        throw new DomainException(
                            'Financial transaction reference is already recorded.'
                        );
                    }

                    $this->persistFinalization(
                        $order,
                        $payment,
                        $attempt,
                        $evidence,
                        $asOf
                    );

                    return PaymentFinalizationOutcome::Finalized;
                }
            );
        } catch (DomainException|ModelNotFoundException) {
            return PaymentFinalizationOutcome::ReviewRequired;
        }
    }

    private function completedCaptureInspector(): PaymentCompletedCaptureInspector
    {
        return new PaymentCompletedCaptureInspector(
            $this->eligibility,
            $this->validator
        );
    }

    /**
     * Permit only the expected financial changes when another
     * worker finalizes the same payment during verification.
     */
    private function assertConcurrentCaptureContext(
        array $before,
        array $after
    ): void {
        $expectedChanges = [
            'order' => [
                'payment_status',
                'updated_at',
            ],
            'payment' => [
                'status',
                'paid_at',
                'updated_at',
            ],
            'attempt' => [
                'status',
                'completed_at',
                'updated_at',
            ],
        ];

        foreach ($expectedChanges as $record => $attributes) {
            foreach ($attributes as $attribute) {
                unset(
                    $before[$record][$attribute],
                    $after[$record][$attribute]
                );
            }
        }

        // The newly recorded capture is an expected addition.
        // All preceding transaction records must remain unchanged.
        $after['transactions'] = array_values(
            array_filter(
                $after['transactions'],
                fn (array $transaction): bool => $transaction['type']
                        !== PaymentTransactionType::Captured->value
            )
        );

        if ($before !== $after) {
            throw new DomainException(
                'Financial context changed during concurrent finalization.'
            );
        }
    }

    /**
     * Acquire locks using the established application order:
     *
     * Order -> Payment -> PaymentAttempt
     *
     * @return array{Order, Payment, PaymentAttempt}
     */
    private function loadLockedContext(
        int $attemptId
    ): array {
        // Discover the parent identifiers without
        // acquiring locks in the reverse order.
        $attemptReference = PaymentAttempt::query()
            ->findOrFail($attemptId);

        $paymentReference = Payment::query()
            ->findOrFail($attemptReference->payment_id);

        $order = Order::query()
            ->lockForUpdate()
            ->findOrFail($paymentReference->order_id);

        $payment = $order->payment()
            ->whereKey($paymentReference->id)
            ->lockForUpdate()
            ->firstOrFail();

        $attempt = $payment->attempts()
            ->whereKey($attemptId)
            ->lockForUpdate()
            ->firstOrFail();

        return [$order, $payment, $attempt];
    }

    /**
     * Capture persisted financial records for comparison
     * before and after external verification.
     *
     * This snapshot remains in memory. It must not be
     * exposed to clients or written to application logs.
     */
    private function snapshot(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        array $context
    ): array {
        return [
            'order' => $order->getRawOriginal(),

            'payment' => $payment->getRawOriginal(),

            'attempt' => $attempt->getRawOriginal(),

            'merchant_context' => $context,

            'transactions' => $payment->transactions()
                ->orderBy('id')
                ->get()
                ->map(
                    fn (PaymentTransaction $transaction): array => $transaction->getRawOriginal()
                )
                ->all(),
        ];
    }

    /**
     * Persist all financial changes inside the caller's
     * existing finalization transaction.
     */
    private function persistFinalization(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt,
        PaymentFinancialEvidence $evidence,
        CarbonImmutable $asOf
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException(
                'Financial capture requires a database transaction.'
            );
        }

        // Preserve the original checkout reference in the
        // transaction ledger.
        $capture = $payment->transactions()->create([
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured,
            'provider_reference' => $attempt->provider_reference,
            'amount_minor' => $evidence->amountMinor,
            'currency' => $evidence->currency,
            'metadata' => [
                'stage' => 'financial_evidence_verified',
            ],
        ]);

        if (! $capture->exists) {
            throw new RuntimeException(
                'Unable to persist captured transaction.'
            );
        }

        // Preserve the actual financial transaction
        // identity separately from the checkout reference.
        //
        // Explicit timestamp formatting retains the
        // precision supported by the capture evidence table.
        $inserted = DB::affectingStatement(
            <<<'SQL'
            INSERT INTO payment_capture_evidence (
                payment_transaction_id,
                provider,
                environment,
                provider_reference,
                provider_transaction_reference,
                merchant_account,
                amount_minor,
                currency,
                source,
                paid_at,
                verified_at,
                created_at,
                updated_at
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (
                provider,
                environment,
                provider_transaction_reference
            ) DO NOTHING
            SQL,
            [
                $capture->id,
                $evidence->provider->value,
                $evidence->environment,
                $evidence->providerReference,
                $evidence->providerTransactionReference,
                $evidence->merchantAccount,
                $evidence->amountMinor,
                $evidence->currency,
                $evidence->source->value,
                $this->evidenceTimestamp($evidence->paidAt),
                $this->evidenceTimestamp($evidence->verifiedAt),
                $this->evidenceTimestamp($asOf),
                $this->evidenceTimestamp($asOf),
            ]
        );

        if ($inserted === 0) {
            // A concurrent capture may have claimed the same
            // financial identity after our initial existence check.
            // Throwing rolls back this transaction's new capture.
            throw new DomainException(
                'Financial transaction reference is already recorded.'
            );
        }

        if ($inserted !== 1) {
            throw new RuntimeException(
                'Unable to persist financial capture evidence.'
            );
        }

        // Complete the successful payment attempt.
        $attempt->status = PaymentAttemptStatus::Succeeded;

        $attempt->completed_at = $asOf->startOfSecond();

        if (! $attempt->save()) {
            throw new RuntimeException(
                'Unable to finalize payment attempt.'
            );
        }

        // Confirm the overall payment using the independently
        // established provider payment timestamp.
        $payment->status = PaymentStatus::Paid;

        $payment->paid_at = $evidence->paidAt
            ->utc()
            ->startOfSecond();

        if (! $payment->save()) {
            throw new RuntimeException(
                'Unable to finalize payment.'
            );
        }

        // Financial confirmation must not automatically
        // change the order fulfillment lifecycle.
        $order->payment_status = 'paid';

        if (! $order->save()) {
            throw new RuntimeException(
                'Unable to update order payment status.'
            );
        }
    }

    private function evidenceTimestamp(
        CarbonImmutable $timestamp
    ): string {
        return $timestamp->utc()->format(
            'Y-m-d H:i:s.uP'
        );
    }

    /**
     * The initial financial persistence implementation
     * requires UTC application and database time handling.
     */
    private function assertUtcClock(): void
    {
        if (
            config('app.timezone') !== 'UTC'
            || date_default_timezone_get() !== 'UTC'
        ) {
            throw new LogicException(
                'Financial finalization requires UTC application timestamps.'
            );
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $timezone = DB::selectOne(
                "SELECT current_setting('TimeZone') AS timezone"
            )->timezone;

            if (! in_array(
                $timezone,
                ['UTC', 'Etc/UTC', 'GMT', 'Etc/GMT'],
                true
            )) {
                throw new LogicException(
                    'Financial finalization requires UTC database timestamps.'
                );
            }
        }
    }
}
