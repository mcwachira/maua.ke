<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use App\Enums\PaymentTransactionType;
use App\Models\PaymentCaptureEvidence;
use App\Models\PaymentTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PaymentCaptureEvidenceModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_capture_evidence_relationships_and_casts(): void
    {
        $transaction = PaymentTransaction::factory()->create([
            'type' => PaymentTransactionType::Captured,
            'provider_reference' => 'ws_CO_test123456',
            'amount_minor' => 400000,
            'currency' => 'KES',
        ]);

        DB::table('payment_capture_evidence')->insert([
            'payment_transaction_id' => $transaction->id,
            'provider' => PaymentProvider::Mpesa->value,
            'environment' => 'sandbox',
            'provider_reference' => 'ws_CO_test123456',
            'provider_transaction_reference' => 'TEST123ABC',
            'merchant_account' => '174379',
            'amount_minor' => 400000,
            'currency' => 'KES',
            'source' => PaymentFinancialEvidenceSource::AuthenticatedProviderApi->value,
            'paid_at' => now()->subMinute(),
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $evidence = $transaction->captureEvidence()
            ->firstOrFail();

        $this->assertInstanceOf(
            PaymentCaptureEvidence::class,
            $evidence
        );

        $this->assertTrue(
            $evidence->paymentTransaction->is($transaction)
        );

        $this->assertSame(
            $transaction->id,
            $evidence->payment_transaction_id
        );

        $this->assertSame(
            PaymentProvider::Mpesa,
            $evidence->provider
        );

        $this->assertSame(
            PaymentFinancialEvidenceSource::AuthenticatedProviderApi,
            $evidence->source
        );

        $this->assertSame(
            400000,
            $evidence->amount_minor
        );

        $this->assertSame(
            'KES',
            $evidence->currency
        );

        $this->assertInstanceOf(
            CarbonImmutable::class,
            $evidence->paid_at
        );

        $this->assertInstanceOf(
            CarbonImmutable::class,
            $evidence->verified_at
        );

        $this->assertTrue(
            $evidence->paid_at->lessThanOrEqualTo(
                $evidence->verified_at
            )
        );
    }

    public function test_legacy_capture_can_exist_without_evidence(): void
    {
        $transaction = PaymentTransaction::factory()->create([
            'type' => PaymentTransactionType::Captured,
        ]);

        $this->assertNull(
            $transaction->captureEvidence
        );
    }

    public function test_non_capture_transaction_does_not_require_evidence(): void
    {
        $transaction = PaymentTransaction::factory()->create([
            'type' => PaymentTransactionType::Processing,
        ]);

        $this->assertNull(
            $transaction->captureEvidence
        );
    }

    public function test_financial_evidence_attributes_are_guarded(): void
    {
        $evidence = new PaymentCaptureEvidence;

        $attributes = [
            'payment_transaction_id',
            'provider',
            'environment',
            'provider_reference',
            'provider_transaction_reference',
            'merchant_account',
            'amount_minor',
            'currency',
            'source',
            'paid_at',
            'verified_at',
            'created_at',
            'updated_at',
        ];

        foreach ($attributes as $attribute) {
            $this->assertFalse(
                $evidence->isFillable($attribute)
            );
        }
    }
}
