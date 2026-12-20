<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentFinalizationOutcome;
use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use App\Services\Payments\Contracts\PaymentFinancialEvidenceProviderInterface;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;
use App\Services\Payments\PaymentFinalizationEligibility;
use App\Services\Payments\PaymentFinalizationPolicy;
use App\Services\Payments\PaymentFinalizationService;
use App\Services\Payments\PaymentFinancialEvidenceProviderRegistry;
use App\Services\Payments\PaymentFinancialEvidenceValidator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PaymentFinalizationServiceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.mpesa.environment' => 'sandbox',
            'services.mpesa.shortcode' => '174379',
            'services.mpesa.party_b' => '174379',
            'services.mpesa.transaction_type' => 'CustomerPayBillOnline',
        ]);

        Http::preventStrayRequests();
    }

    private function createFixture(
        string $reference = 'ws_CO_test123456'
    ): array {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'subtotal_minor' => 350000,
            'delivery_fee_minor' => 50000,
            'discount_minor' => 0,
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'provider' => PaymentProvider::Mpesa,
            'method' => PaymentMethod::Mpesa,
            'status' => PaymentStatus::Processing,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'paid_at' => null,
            'expires_at' => now()->addMinutes(15),
        ]);

        $attempt = PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => 1,
                'provider' => PaymentProvider::Mpesa,
                'status' => PaymentAttemptStatus::Processing,
                'provider_reference' => $reference,
                'amount_minor' => 400000,
                'started_at' => now()->subMinutes(10),
                'completed_at' => null,
                'response_payload' => [
                    'MerchantRequestID' => 'merchant-'.$reference,
                    'CheckoutRequestID' => $reference,
                    'ResponseCode' => '0',
                ],
            ]);

        $attempt->update([
            'request_payload' => [
                'environment' => 'sandbox',
                'BusinessShortCode' => '174379',
                'PartyB' => '174379',
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => 4000,
                'AccountReference' => 'A'.$attempt->id,
            ],
        ]);

        $payment->transactions()->create([
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Initiated,
            'provider_reference' => null,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'metadata' => [
                'stage' => 'submission_reserved',
                'account_reference' => 'A'.$attempt->id,
            ],
        ]);

        $payment->transactions()->create([
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Processing,
            'provider_reference' => $reference,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'metadata' => [
                'stage' => 'provider_accepted',
                'merchant_request_id' => 'merchant-'.$reference,
            ],
        ]);

        return [$order, $payment, $attempt];
    }

    private function createEvidence(
        PaymentAttempt $attempt,
        array $overrides = []
    ): PaymentFinancialEvidence {
        return new PaymentFinancialEvidence(
            ...array_replace([
                'provider' => PaymentProvider::Mpesa,
                'environment' => 'sandbox',
                'providerReference' => $attempt->provider_reference,
                'providerTransactionReference' => 'TEST123ABC',
                'merchantAccount' => '174379',
                'amountMinor' => 400000,
                'currency' => 'KES',
                'status' => PaymentVerificationStatus::Paid,
                'source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
                'paidAt' => CarbonImmutable::instance(
                    $attempt->started_at
                )->addSeconds(5)->setMicrosecond(123456),
                'verifiedAt' => CarbonImmutable::now('UTC'),
            ], $overrides)
        );
    }

    private function serviceReturning(
        ?PaymentFinancialEvidence $evidence,
        ?Closure $duringVerification = null
    ): PaymentFinalizationService {
        $provider = $this->createMock(
            PaymentFinancialEvidenceProviderInterface::class
        );

        $provider->method('provider')
            ->willReturn(PaymentProvider::Mpesa);

        $provider->expects($this->once())
            ->method('verifyFinancialEvidence')
            ->willReturnCallback(
                function (
                    PaymentAttempt $attempt
                ) use ($evidence, $duringVerification) {
                    // Independent provider verification must
                    // occur outside database transactions.
                    $this->assertSame(
                        0,
                        DB::transactionLevel()
                    );

                    if ($duringVerification !== null) {
                        $duringVerification($attempt);
                    }

                    return $evidence;
                }
            );

        return new PaymentFinalizationService(
            new PaymentFinancialEvidenceProviderRegistry([
                $provider,
            ]),
            new PaymentFinalizationPolicy,
            new PaymentFinalizationEligibility,
            new PaymentFinancialEvidenceValidator,
        );
    }

    private function assertUnresolved(
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt
    ): void {
        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->fresh()->status
        );

        $this->assertNull(
            $payment->fresh()->paid_at
        );

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $attempt->fresh()->status
        );

        $this->assertNull(
            $attempt->fresh()->completed_at
        );

        $this->assertDatabaseMissing(
            'payment_transactions',
            [
                'payment_id' => $payment->id,
                'type' => PaymentTransactionType::Captured->value,
            ]
        );
    }

    public function test_atomically_finalizes_verified_payment(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $service = $this->serviceReturning($evidence);

        $outcome = $service->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $outcome
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertTrue(
            $payment->fresh()->paid_at->equalTo(
                $evidence->paidAt->startOfSecond()
            )
        );

        $this->assertSame(
            PaymentAttemptStatus::Succeeded,
            $attempt->fresh()->status
        );

        $this->assertNotNull(
            $attempt->fresh()->completed_at
        );

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        // Financial finalization must not change fulfillment.
        $this->assertSame(
            'pending',
            $order->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            3
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );

        $capture = $payment->transactions()
            ->where(
                'type',
                PaymentTransactionType::Captured->value
            )
            ->sole();

        $this->assertSame(
            $attempt->id,
            $capture->payment_attempt_id
        );

        $this->assertSame(
            $attempt->provider_reference,
            $capture->provider_reference
        );

        $this->assertSame(
            400000,
            $capture->amount_minor
        );

        $this->assertSame(
            'KES',
            $capture->currency
        );

        $stored = $capture->captureEvidence()->sole();

        $this->assertSame(
            'TEST123ABC',
            $stored->provider_transaction_reference
        );

        $this->assertSame(
            $evidence->provider,
            $stored->provider
        );

        $this->assertSame(
            $evidence->environment,
            $stored->environment
        );

        $this->assertSame(
            $evidence->merchantAccount,
            $stored->merchant_account
        );

        $this->assertSame(
            $evidence->providerReference,
            $stored->provider_reference
        );

        $this->assertSame(
            $evidence->source,
            $stored->source
        );

        $this->assertSame(
            $evidence->amountMinor,
            $stored->amount_minor
        );

        $this->assertSame(
            $evidence->currency,
            $stored->currency
        );

        $this->assertTrue(
            $stored->paid_at->equalTo($evidence->paidAt)
        );

        $this->assertTrue(
            $stored->verified_at->equalTo($evidence->verifiedAt)
        );
    }

    public function test_default_application_has_no_approved_provider(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $outcome = app(
            PaymentFinalizationService::class
        )->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::VerificationUnavailable,
            $outcome
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );
    }

    public function test_missing_financial_evidence_remains_unresolved(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $outcome = $this->serviceReturning(null)
            ->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::Unresolved,
            $outcome
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );
    }

    public function test_unknown_evidence_does_not_capture_payment(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence(
            $attempt,
            [
                'status' => PaymentVerificationStatus::Unknown,
            ]
        );

        $outcome = $this->serviceReturning($evidence)
            ->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::Unresolved,
            $outcome
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );
    }

    public static function conflictingEvidence(): array
    {
        return [
            'wrong provider' => [
                'provider', PaymentProvider::Paystack,
            ],

            'wrong environment' => [
                'environment', 'production',
            ],

            'wrong checkout reference' => [
                'providerReference', 'other-checkout',
            ],

            'wrong merchant' => [
                'merchantAccount', '600123',
            ],

            'wrong amount' => [
                'amountMinor', 100,
            ],

            'wrong currency' => [
                'currency', 'USD',
            ],

            'unapproved evidence source' => [
                'source',
                PaymentFinancialEvidenceSource::AuthenticatedMerchantStatement,
            ],
        ];
    }

    #[DataProvider('conflictingEvidence')]
    public function test_conflicting_evidence_requires_review(
        string $attribute,
        mixed $value
    ): void {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence(
            $attempt,
            [$attribute => $value]
        );

        $outcome = $this->serviceReturning($evidence)
            ->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $outcome
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );
    }

    public function test_stale_financial_evidence_requires_review(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence(
            $attempt,
            [
                'verifiedAt' => CarbonImmutable::now('UTC')
                    ->subSeconds(301),
            ]
        );

        $outcome = $this->serviceReturning($evidence)
            ->finalize($attempt->id);

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $outcome
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );
    }

    public function test_revalidates_financial_records_after_verification(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $service = $this->serviceReturning(
            $evidence,
            function (PaymentAttempt $current): void {
                $response = $current->response_payload;

                // The new reference remains structurally valid
                // but differs from the original context.
                $response['MerchantRequestID'] =
                    'changed-merchant-reference';

                PaymentAttempt::query()
                    ->findOrFail($current->id)
                    ->update([
                        'response_payload' => $response,
                    ]);
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $service->finalize($attempt->id)
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );
    }

    public function test_revalidates_merchant_configuration_after_verification(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $service = $this->serviceReturning(
            $evidence,
            function (): void {
                config([
                    'services.mpesa.party_b' => '600123',
                ]);
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $service->finalize($attempt->id)
        );

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );
    }

    public function test_cannot_reuse_financial_identity_for_another_payment(): void
    {
        [, $firstPayment, $firstAttempt] =
            $this->createFixture('ws_CO_first');

        $firstEvidence = $this->createEvidence(
            $firstAttempt
        );

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning($firstEvidence)
                ->finalize($firstAttempt->id)
        );

        [$secondOrder, $secondPayment, $secondAttempt] =
            $this->createFixture('ws_CO_second');

        $secondEvidence = $this->createEvidence(
            $secondAttempt
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $this->serviceReturning($secondEvidence)
                ->finalize($secondAttempt->id)
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $firstPayment->fresh()->status
        );

        $this->assertUnresolved(
            $secondOrder,
            $secondPayment,
            $secondAttempt
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );
    }

    public function test_rolls_back_all_financial_changes_on_persistence_failure(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        // Inject a failure after the capture, financial
        // evidence and payment statuses have been written.
        Event::listen(
            'eloquent.saving: '.Order::class,
            function (Order $savingOrder): void {
                if ($savingOrder->payment_status === 'paid') {
                    throw new RuntimeException(
                        'Simulated order persistence failure.'
                    );
                }
            }
        );

        try {
            $this->serviceReturning($evidence)
                ->finalize($attempt->id);

            $this->fail(
                'Expected a financial persistence failure.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated order persistence failure.',
                $exception->getMessage()
            );
        }

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            2
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );
    }

    public function test_rejects_invocation_inside_existing_transaction(): void
    {
        [, , $attempt] = $this->createFixture();

        DB::beginTransaction();

        try {
            $this->expectException(LogicException::class);

            app(PaymentFinalizationService::class)
                ->finalize($attempt->id);
        } finally {
            DB::rollBack();
        }
    }

    public function test_repeated_finalization_cannot_create_another_capture(): void
    {
        [, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $service = $this->serviceReturning($evidence);

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $service->finalize($attempt->id)
        );

        // Repeated finalization must recognize the existing
        // independently verified capture without querying again.
        $this->assertSame(
            PaymentFinalizationOutcome::AlreadyFinalized,
            $service->finalize($attempt->id)
        );

        $this->assertSame(
            1,
            $payment->transactions()
                ->where(
                    'type',
                    PaymentTransactionType::Captured->value
                )
                ->count()
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );
    }

    public function test_historical_capture_remains_finalized_after_expiry(): void
    {
        [$order, $payment, $attempt] =
            $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning($evidence)
                ->finalize($attempt->id)
        );

        $before = (array) DB::table('payment_capture_evidence')
            ->first();

        $this->travelTo(now()->addMinutes(20));

        try {
            $this->assertTrue(
                CarbonImmutable::now('UTC')
                    ->greaterThan($payment->expires_at)
            );

            // No provider registration is required to
            // recognize an existing verified capture.
            $this->assertSame(
                PaymentFinalizationOutcome::AlreadyFinalized,
                app(PaymentFinalizationService::class)
                    ->finalize($attempt->id)
            );

            $this->assertSame(
                $before,
                (array) DB::table('payment_capture_evidence')
                    ->first()
            );

            $this->assertSame(
                PaymentStatus::Paid,
                $payment->fresh()->status
            );

            $this->assertSame(
                'paid',
                $order->fresh()->payment_status
            );

            $this->assertDatabaseCount(
                'payment_capture_evidence',
                1
            );

            $this->assertDatabaseCount(
                'payment_transactions',
                3
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_capture_without_financial_evidence_requires_review(): void
    {
        [, $payment, $attempt] = $this->createFixture();

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning(
                $this->createEvidence($attempt)
            )->finalize($attempt->id)
        );

        // Simulate legacy or inconsistent persisted history.
        DB::table('payment_capture_evidence')->delete();

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            app(PaymentFinalizationService::class)
                ->finalize($attempt->id)
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            3
        );
    }

    public function test_paid_payment_without_capture_requires_review(): void
    {
        [, $payment, $attempt] = $this->createFixture();

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning(
                $this->createEvidence($attempt)
            )->finalize($attempt->id)
        );

        DB::table('payment_capture_evidence')->delete();

        $payment->transactions()
            ->where(
                'type',
                PaymentTransactionType::Captured->value
            )
            ->delete();

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            app(PaymentFinalizationService::class)
                ->finalize($attempt->id)
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            2
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );
    }

    public static function conflictingStoredEvidence(): array
    {
        return [
            'wrong amount' => [
                'amount_minor',
                100,
            ],

            'wrong merchant' => [
                'merchant_account',
                '600123',
            ],

            'wrong checkout reference' => [
                'provider_reference',
                'another-checkout',
            ],

            'unapproved source' => [
                'source',
                PaymentFinancialEvidenceSource::AuthenticatedMerchantStatement->value,
            ],
        ];
    }

    #[DataProvider('conflictingStoredEvidence')]
    public function test_conflicting_stored_evidence_requires_review(
        string $attribute,
        mixed $value
    ): void {
        [, $payment, $attempt] = $this->createFixture();

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning(
                $this->createEvidence($attempt)
            )->finalize($attempt->id)
        );

        DB::table('payment_capture_evidence')->update([
            $attribute => $value,
        ]);

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            app(PaymentFinalizationService::class)
                ->finalize($attempt->id)
        );

        // Never silently repair historical evidence.
        $this->assertDatabaseHas(
            'payment_capture_evidence',
            [$attribute => $value]
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            3
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );
    }

    public function test_interleaved_finalization_recognizes_consistent_capture(): void
    {
        [, $payment, $attempt] = $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $first = $this->serviceReturning($evidence);

        $second = $this->serviceReturning(
            $evidence,
            function () use ($first, $attempt): void {
                $this->assertSame(
                    PaymentFinalizationOutcome::Finalized,
                    $first->finalize($attempt->id)
                );
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::AlreadyFinalized,
            $second->finalize($attempt->id)
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            3
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );
    }

    public function test_interleaved_conflicting_capture_requires_review(): void
    {
        [, $payment, $attempt] = $this->createFixture();

        $firstEvidence = $this->createEvidence($attempt);

        $secondEvidence = $this->createEvidence(
            $attempt,
            [
                'providerTransactionReference' => 'OTHER123ABC',
            ]
        );

        $first = $this->serviceReturning($firstEvidence);

        $second = $this->serviceReturning(
            $secondEvidence,
            function () use ($first, $attempt): void {
                $this->assertSame(
                    PaymentFinalizationOutcome::Finalized,
                    $first->finalize($attempt->id)
                );
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $second->finalize($attempt->id)
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertDatabaseHas(
            'payment_capture_evidence',
            [
                'provider_transaction_reference' => 'TEST123ABC',
            ]
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );
    }

    public function test_interleaved_capture_does_not_hide_context_changes(): void
    {
        [, $payment, $attempt] = $this->createFixture();

        $evidence = $this->createEvidence($attempt);

        $first = $this->serviceReturning($evidence);

        $second = $this->serviceReturning(
            $evidence,
            function (
                PaymentAttempt $current
            ) use ($first, $attempt): void {
                $response = $current->response_payload;

                $response['MerchantRequestID'] =
                    'changed-merchant-reference';

                PaymentAttempt::query()
                    ->findOrFail($attempt->id)
                    ->update([
                        'response_payload' => $response,
                    ]);

                $this->assertSame(
                    PaymentFinalizationOutcome::Finalized,
                    $first->finalize($attempt->id)
                );
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $second->finalize($attempt->id)
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );
    }

    public function test_late_financial_identity_conflict_rolls_back_new_capture(): void
    {
        [, $firstPayment, $firstAttempt] =
            $this->createFixture('ws_CO_first');

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning(
                $this->createEvidence($firstAttempt)
            )->finalize($firstAttempt->id)
        );

        // Temporarily remove the evidence to simulate a
        // conflict appearing after the initial lookup.
        $original = (array) DB::table('payment_capture_evidence')
            ->first();

        DB::table('payment_capture_evidence')->delete();

        [$order, $payment, $attempt] =
            $this->createFixture('ws_CO_second');

        $injected = false;

        Event::listen(
            'eloquent.created: '.PaymentTransaction::class,
            function (
                PaymentTransaction $transaction
            ) use ($attempt, $original, &$injected): void {
                if (
                    $transaction->type === PaymentTransactionType::Captured
                    && $transaction->payment_attempt_id === $attempt->id
                ) {
                    DB::table('payment_capture_evidence')
                        ->insert($original);

                    $injected = true;
                }
            }
        );

        $this->assertSame(
            PaymentFinalizationOutcome::ReviewRequired,
            $this->serviceReturning(
                $this->createEvidence($attempt)
            )->finalize($attempt->id)
        );

        $this->assertTrue($injected);

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );

        $this->assertSame(
            PaymentStatus::Paid,
            $firstPayment->fresh()->status
        );

        // Both the losing capture and the simulated
        // in-transaction evidence injection roll back.
        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            5
        );
    }

    public function test_unrelated_database_conflict_is_not_suppressed(): void
    {
        [, , $firstAttempt] =
            $this->createFixture('ws_CO_first');

        $this->assertSame(
            PaymentFinalizationOutcome::Finalized,
            $this->serviceReturning(
                $this->createEvidence($firstAttempt)
            )->finalize($firstAttempt->id)
        );

        $template = (array) DB::table('payment_capture_evidence')
            ->first();

        unset($template['id']);

        [$order, $payment, $attempt] =
            $this->createFixture('ws_CO_second');

        $injected = false;

        Event::listen(
            'eloquent.created: '.PaymentTransaction::class,
            function (
                PaymentTransaction $transaction
            ) use ($attempt, $template, &$injected): void {
                if (
                    $transaction->type === PaymentTransactionType::Captured
                    && $transaction->payment_attempt_id === $attempt->id
                ) {
                    DB::table('payment_capture_evidence')
                        ->insert(array_replace($template, [
                            'payment_transaction_id' => $transaction->id,
                            'provider_reference' => $attempt->provider_reference,
                            'provider_transaction_reference' => 'OTHER123ABC',
                        ]));

                    $injected = true;
                }
            }
        );

        $evidence = $this->createEvidence(
            $attempt,
            [
                'providerTransactionReference' => 'SECOND123ABC',
            ]
        );

        try {
            $this->serviceReturning($evidence)
                ->finalize($attempt->id);

            $this->fail(
                'Expected an unrelated database uniqueness failure.'
            );
        } catch (QueryException) {
            $this->assertTrue($injected);
        }

        $this->assertUnresolved(
            $order,
            $payment,
            $attempt
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );

        $this->assertDatabaseCount(
            'payment_transactions',
            5
        );
    }
}
