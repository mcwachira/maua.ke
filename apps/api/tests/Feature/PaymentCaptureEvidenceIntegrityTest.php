<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use App\Enums\PaymentTransactionType;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentCaptureEvidenceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a synthetic captured transaction solely
     * for database integrity testing.
     */
    private function createCapture(
        PaymentProvider $provider = PaymentProvider::Mpesa
    ): PaymentTransaction {
        $payment = Payment::factory()->create([
            'provider' => $provider,
        ]);

        $attempt = PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => 1,
                'provider' => $provider,
                'status' => PaymentAttemptStatus::Succeeded,
                'amount_minor' => $payment->amount_minor,
                'started_at' => now()->subMinute(),
                'completed_at' => now(),
            ]);

        return PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
        ]);
    }

    /**
     * Insert synthetic evidence directly to test
     * database constraints, not payment authorization.
     */
    private function recordEvidence(
        PaymentTransaction $transaction,
        array $overrides = []
    ): void {
        DB::table('payment_capture_evidence')->insert(
            array_replace(
                [
                    'payment_transaction_id' => $transaction->id,
                    'provider' => $transaction->payment->provider->value,
                    'environment' => 'sandbox',
                    'provider_reference' => 'REQUEST-'.$transaction->id,
                    'provider_transaction_reference' => 'TEST123ABC',
                    'merchant_account' => '174379',
                    'amount_minor' => $transaction->amount_minor,
                    'currency' => $transaction->currency,
                    'source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi->value,
                    'paid_at' => now()->subSeconds(30),
                    'verified_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                $overrides
            )
        );
    }

    public function test_cannot_reuse_financial_reference_across_payments(): void
    {
        $firstCapture = $this->createCapture();

        $secondCapture = $this->createCapture();

        $this->assertNotSame(
            $firstCapture->payment_id,
            $secondCapture->payment_id
        );

        $this->recordEvidence($firstCapture);

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            1
        );

        $this->expectException(
            UniqueConstraintViolationException::class
        );

        $this->recordEvidence($secondCapture);
    }

    public function test_changing_merchant_cannot_bypass_reference_uniqueness(): void
    {
        $firstCapture = $this->createCapture();

        $secondCapture = $this->createCapture();

        $this->recordEvidence(
            $firstCapture,
            ['merchant_account' => '174379']
        );

        $this->expectException(
            UniqueConstraintViolationException::class
        );

        $this->recordEvidence(
            $secondCapture,
            ['merchant_account' => '600123']
        );
    }

    public function test_different_financial_references_are_allowed(): void
    {
        $firstCapture = $this->createCapture();

        $secondCapture = $this->createCapture();

        $this->recordEvidence(
            $firstCapture,
            [
                'provider_transaction_reference' => 'TEST123ABC',
            ]
        );

        $this->recordEvidence(
            $secondCapture,
            [
                'provider_transaction_reference' => 'TEST456XYZ',
            ]
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            2
        );
    }

    public function test_same_reference_in_different_environments_is_allowed(): void
    {
        $sandboxCapture = $this->createCapture();

        $productionCapture = $this->createCapture();

        $this->recordEvidence(
            $sandboxCapture,
            ['environment' => 'sandbox']
        );

        $this->recordEvidence(
            $productionCapture,
            ['environment' => 'production']
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            2
        );
    }

    public function test_same_reference_from_different_providers_is_allowed(): void
    {
        $mpesaCapture = $this->createCapture(
            PaymentProvider::Mpesa
        );

        $paystackCapture = $this->createCapture(
            PaymentProvider::Paystack
        );

        $this->recordEvidence($mpesaCapture);

        $this->recordEvidence(
            $paystackCapture,
            ['merchant_account' => 'merchant-test-123']
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            2
        );

        $this->assertDatabaseHas(
            'payment_capture_evidence',
            [
                'provider' => PaymentProvider::Mpesa->value,
                'provider_transaction_reference' => 'TEST123ABC',
            ]
        );

        $this->assertDatabaseHas(
            'payment_capture_evidence',
            [
                'provider' => PaymentProvider::Paystack->value,
                'provider_transaction_reference' => 'TEST123ABC',
            ]
        );
    }

    public function test_capture_cannot_have_multiple_evidence_records(): void
    {
        $capture = $this->createCapture();

        $this->recordEvidence($capture);

        $this->expectException(
            UniqueConstraintViolationException::class
        );

        $this->recordEvidence(
            $capture,
            [
                'provider_transaction_reference' => 'TEST456XYZ',
            ]
        );
    }

    public static function requiredIdentityFields(): array
    {
        return [
            'provider' => ['provider'],
            'environment' => ['environment'],
            'transaction reference' => [
                'provider_transaction_reference',
            ],
        ];
    }

    #[DataProvider('requiredIdentityFields')]
    public function test_null_identity_fields_are_rejected(
        string $field
    ): void {
        $capture = $this->createCapture();

        $this->expectException(QueryException::class);

        $this->recordEvidence(
            $capture,
            [$field => null]
        );
    }

    public function test_legacy_capture_history_remains_compatible(): void
    {
        $capture = $this->createCapture();

        $this->assertDatabaseHas(
            'payment_transactions',
            [
                'id' => $capture->id,
                'type' => PaymentTransactionType::Captured->value,
            ]
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );
    }

    public function test_cannot_delete_transaction_with_recorded_evidence(): void
    {
        $capture = $this->createCapture();

        $this->recordEvidence($capture);

        $this->expectException(QueryException::class);

        $capture->delete();
    }
}
