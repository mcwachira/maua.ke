<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentFinalizationEligibility;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentFinalizationEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $asOf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asOf = CarbonImmutable::parse(
            '2026-12-20T00:00:00Z'
        );
    }

    private function createFixture(): array
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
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
            'expires_at' => $this->asOf->addMinutes(15),
        ]);

        $attempt = PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => 1,
                'status' => PaymentAttemptStatus::Processing,
                'provider' => PaymentProvider::Mpesa,
                'provider_reference' => 'ws_CO_test123456',
                'amount_minor' => 400000,
                'started_at' => $this->asOf->subMinute(),
                'completed_at' => null,
                'response_payload' => [
                    'MerchantRequestID' => 'merchant-test123',
                    'CheckoutRequestID' => 'ws_CO_test123456',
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
            ],
        ]);

        $payment->transactions()->create([
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Processing,
            'provider_reference' => $attempt->provider_reference,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'metadata' => [
                'stage' => 'provider_accepted',
            ],
        ]);

        return compact('order', 'payment', 'attempt');
    }

    private function validate(array $fixture): void
    {
        (new PaymentFinalizationEligibility)->assertEligible(
            $fixture['order'],
            $fixture['payment'],
            $fixture['attempt'],
            $this->asOf
        );
    }

    public function test_accepts_consistent_unresolved_payment(): void
    {
        $fixture = $this->createFixture();

        $this->validate($fixture);

        $this->assertDatabaseCount(
            'payment_transactions',
            2
        );

        $this->assertDatabaseCount(
            'payment_capture_evidence',
            0
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $fixture['payment']->fresh()->status
        );
    }

    public static function invalidStates(): array
    {
        return [
            'cancelled order' => [
                'order', 'status', 'cancelled',
            ],

            'already paid order' => [
                'order', 'payment_status', 'paid',
            ],

            'pending payment' => [
                'payment', 'status', PaymentStatus::Pending,
            ],

            'existing payment timestamp' => [
                'payment', 'paid_at', '2026-12-19 23:59:30',
            ],

            'expired payment' => [
                'payment', 'expires_at', '2026-12-19 23:59:00',
            ],

            'exact expiration boundary' => [
                'payment', 'expires_at', '2026-12-20 00:00:00',
            ],

            'cancelled attempt' => [
                'attempt', 'status', PaymentAttemptStatus::Cancelled,
            ],

            'completed attempt' => [
                'attempt', 'completed_at', '2026-12-19 23:59:30',
            ],

            'missing attempt start' => [
                'attempt', 'started_at', null,
            ],

            'future attempt start' => [
                'attempt', 'started_at', '2026-12-20 00:01:00',
            ],

            'previous non-payment verification' => [
                'attempt', 'non_payment_verified_at', '2026-12-19 23:59:30',
            ],

            'conflicting non-payment source' => [
                'attempt', 'non_payment_verification_source', 'mpesa_stk_query',
            ],

            'existing failure code' => [
                'attempt', 'failure_code', 'submission_unknown',
            ],

            'second attempt number' => [
                'attempt', 'attempt_number', 2,
            ],

            'incorrect order total' => [
                'order', 'total_minor', 500000,
            ],

            'incorrect payment amount' => [
                'payment', 'amount_minor', 500000,
            ],

            'incorrect attempt amount' => [
                'attempt', 'amount_minor', 500000,
            ],

            'incorrect order currency' => [
                'order', 'currency', 'USD',
            ],

            'incorrect payment relationship' => [
                'attempt', 'payment_id', 999999,
            ],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_rejects_ineligible_financial_state(
        string $record,
        string $attribute,
        mixed $value
    ): void {
        $fixture = $this->createFixture();

        // Deliberately construct inconsistent model state
        // without changing persisted financial records.
        $fixture[$record]->forceFill([
            $attribute => $value,
        ]);

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public static function invalidSubmissionEvidence(): array
    {
        return [
            'incorrect submitted amount' => [
                'request_payload', 'Amount', 5000,
            ],

            'noncanonical submitted amount' => [
                'request_payload', 'Amount', '4000',
            ],

            'incorrect account reference' => [
                'request_payload', 'AccountReference', 'A999999',
            ],

            'missing merchant request reference' => [
                'response_payload', 'MerchantRequestID', null,
            ],

            'incorrect checkout reference' => [
                'response_payload', 'CheckoutRequestID', 'other-checkout',
            ],

            'unsuccessful provider acceptance' => [
                'response_payload', 'ResponseCode', '1',
            ],

            'noncanonical provider response code' => [
                'response_payload', 'ResponseCode', 0,
            ],
        ];
    }

    #[DataProvider('invalidSubmissionEvidence')]
    public function test_rejects_invalid_submission_evidence(
        string $payloadAttribute,
        string $field,
        mixed $value
    ): void {
        $fixture = $this->createFixture();

        $attempt = $fixture['attempt'];

        $payload = $attempt->{$payloadAttribute};

        $payload[$field] = $value;

        $attempt->{$payloadAttribute} = $payload;

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_missing_submission_context(): void
    {
        $fixture = $this->createFixture();

        $fixture['attempt']->request_payload = null;

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_additional_payment_attempt(): void
    {
        $fixture = $this->createFixture();

        PaymentAttempt::factory()
            ->for($fixture['payment'])
            ->create([
                'attempt_number' => 2,
                'status' => PaymentAttemptStatus::Failed,
            ]);

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_existing_capture(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->transactions()->create([
            'payment_attempt_id' => $fixture['attempt']->id,
            'type' => PaymentTransactionType::Captured,
            'provider_reference' => $fixture['attempt']->provider_reference,
            'amount_minor' => 400000,
            'currency' => 'KES',
        ]);

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_missing_processing_transaction(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->transactions()
            ->where('type', PaymentTransactionType::Processing->value)
            ->delete();

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_inconsistent_transaction_amount(): void
    {
        $fixture = $this->createFixture();

        $fixture['payment']->transactions()
            ->where('type', PaymentTransactionType::Processing->value)
            ->update([
                'amount_minor' => 500000,
            ]);

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }

    public function test_rejects_conflicting_transaction_association(): void
    {
        $fixture = $this->createFixture();

        $otherPayment = Payment::factory()->create();

        PaymentTransaction::factory()->create([
            'payment_id' => $otherPayment->id,
            'payment_attempt_id' => $fixture['attempt']->id,
            'type' => PaymentTransactionType::Processing,
            'amount_minor' => 400000,
            'currency' => 'KES',
        ]);

        $this->expectException(DomainException::class);

        $this->validate($fixture);
    }
}
