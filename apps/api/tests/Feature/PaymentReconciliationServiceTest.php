<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Enums\PaymentVerificationStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentTransaction;
use App\Services\Payments\Contracts\PaymentProviderInterface;
use App\Services\Payments\DTOs\PaymentVerificationResult;
use App\Services\Payments\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentReconciliationServiceTest extends TestCase
{
    use RefreshDatabase;

    public static function invalidFinancialConfigurations(): array
    {
        return [
            'payment amount differs from order' => [
                400000,
                350000,
                350000,
                'KES',
                'KES',
            ],
            'attempt amount differs from payment' => [
                400000,
                400000,
                350000,
                'KES',
                'KES',
            ],
            'zero amounts' => [
                0,
                0,
                0,
                'KES',
                'KES',
            ],
            'currency mismatch' => [
                400000,
                400000,
                400000,
                'KES',
                'USD',
            ],
            'unsupported matching currency' => [
                400000,
                400000,
                400000,
                'USD',
                'USD',
            ],
        ];
    }

    public static function invalidVerificationTimestamps(): array
    {
        return [
            'verification before attempt started' => [
                -120,
                -60,
                -180,
            ],
            'verification before attempt completed' => [
                -120,
                -60,
                -90,
            ],
            'verification in the future' => [
                -120,
                -60,
                300,
            ],
            'missing attempt start timestamp' => [
                null,
                -60,
                0,
            ],
            'missing attempt completion timestamp' => [
                -120,
                null,
                0,
            ],
            'completion before attempt started' => [
                -60,
                -120,
                0,
            ],
        ];
    }

    public function test_verified_non_payment_persists_verification_evidence(): void
    {

        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);
        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $queriedAt = CarbonImmutable::now()->startOfSecond();

        $payload = [
            'checkout_request_id' => $attempt->provider_reference,
            'result_code' => 1032,
        ];

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: $queriedAt,
            resultCode: '1032',
            resultDescription: 'Request cancelled by user.',
            payload: $payload,
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNotNull(
            $attempt->non_payment_verified_at
        );

        $this->assertTrue(
            $queriedAt->equalTo($attempt->non_payment_verified_at)
        );

        $this->assertSame(
            'mpesa_stk_query',
            $attempt->non_payment_verification_source
        );

        $this->assertSame(
            $payload,
            $attempt->non_payment_verification_payload
        );

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame(
            'pending',
            $order->payment_status
        );

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    #[DataProvider('inconclusiveVerificationStatuses')]
    public function test_inconclusive_verification_does_not_persist_non_payment_evidence(
        PaymentVerificationStatus $verificationStatus,
    ): void {

        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: $verificationStatus,
            queriedAt: CarbonImmutable::now(),
            resultDescription: 'Payment outcome is not definitive.',
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public static function inconclusiveVerificationStatuses(): array
    {
        return [
            'unknown outcome' => [
                PaymentVerificationStatus::Unknown,
            ],
            'pending outcome' => [
                PaymentVerificationStatus::Pending,
            ],
        ];
    }

    public function test_paid_verification_does_not_persist_non_payment_evidence(): void
    {

        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::Paid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '0',
            resultDescription: 'Payment successful.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 0,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_mismatched_provider_does_not_persist_verification_evidence(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Paystack,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_mismatched_provider_reference_does_not_persist_verification_evidence(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);
        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: 'DIFFERENT_CHECKOUT_REQUEST_ID',
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => 'DIFFERENT_CHECKOUT_REQUEST_ID',
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            'TEST_CHECKOUT_REQUEST_ID',
            $attempt->provider_reference
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_provider_communication_failure_preserves_payment_state(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andThrow(
                new \RuntimeException('Provider connection timed out.')
            );

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        try {
            $service->reconcile($attempt);

            $this->fail('Expected provider communication exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Provider connection timed out.',
                $exception->getMessage()
            );
        }

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame('1032', $attempt->failure_code);

        $this->assertSame(
            'TEST_CHECKOUT_REQUEST_ID',
            $attempt->provider_reference
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_captured_payment_does_not_accept_non_payment_evidence(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $transaction = PaymentTransaction::factory()->create([
            'payment_id' => $payment->id,
            'payment_attempt_id' => $attempt->id,
            'type' => PaymentTransactionType::Captured,
            'provider_reference' => $attempt->provider_reference,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();
        $transaction->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);

        $this->assertSame(
            PaymentTransactionType::Captured,
            $transaction->type
        );

        $this->assertSame(
            $payment->amount_minor,
            $transaction->amount_minor
        );

        $this->assertSame(
            $attempt->id,
            $transaction->payment_attempt_id
        );

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 1);
    }

    public function test_repeated_reconciliation_preserves_original_verification_evidence(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(10),
            'completed_at' => now()->subMinutes(9),
        ]);

        $firstQueriedAt = CarbonImmutable::now()
            ->subMinutes(5)
            ->startOfSecond();

        $secondQueriedAt = CarbonImmutable::now()
            ->startOfSecond();

        $firstPayload = [
            'checkout_request_id' => $attempt->provider_reference,
            'result_code' => 1032,
            'result_description' => 'Original verification.',
        ];

        $secondPayload = [
            'checkout_request_id' => $attempt->provider_reference,
            'result_code' => 1032,
            'result_description' => 'Repeated verification.',
        ];

        $firstResult = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: $firstQueriedAt,
            resultCode: '1032',
            resultDescription: 'Original verification.',
            payload: $firstPayload,
        );

        $secondResult = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: $secondQueriedAt,
            resultCode: '1032',
            resultDescription: 'Repeated verification.',
            payload: $secondPayload,
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->twice()
            ->with($attempt->provider_reference)
            ->andReturn($firstResult, $secondResult);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        // First reconciliation.
        $service->reconcile($attempt);

        $attempt->refresh();

        $this->assertNotNull($attempt->non_payment_verified_at);

        $this->assertTrue(
            $firstQueriedAt->equalTo($attempt->non_payment_verified_at)
        );

        $this->assertSame(
            $firstPayload,
            $attempt->non_payment_verification_payload
        );

        // Second reconciliation.
        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertTrue(
            $firstQueriedAt->equalTo($attempt->non_payment_verified_at)
        );

        $this->assertSame(
            'mpesa_stk_query',
            $attempt->non_payment_verification_source
        );

        $this->assertSame(
            $firstPayload,
            $attempt->non_payment_verification_payload
        );

        $this->assertNotSame(
            $secondPayload,
            $attempt->non_payment_verification_payload
        );

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public function test_attempt_state_change_during_verification_prevents_evidence_persistence(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturnUsing(function () use ($attempt, $result) {
                // Simulate a database state change while
                // the provider request is in progress.
                PaymentAttempt::query()
                    ->whereKey($attempt->id)
                    ->update([
                        'status' => PaymentAttemptStatus::Succeeded->value,
                        'completed_at' => now(),
                        'failure_code' => null,
                        'failure_message' => null,
                    ]);

                return $result;
            });

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Succeeded,
            $attempt->status
        );

        $this->assertNull($attempt->failure_code);
        $this->assertNull($attempt->failure_message);

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    #[DataProvider('invalidFinancialConfigurations')]
    public function test_invalid_financial_configuration_prevents_verification(
        int $orderAmount,
        int $paymentAmount,
        int $attemptAmount,
        string $orderCurrency,
        string $paymentCurrency
    ): void {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => $orderAmount,
            'currency' => $orderCurrency,
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $paymentAmount,
            'currency' => $paymentCurrency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $attemptAmount,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: CarbonImmutable::now(),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);
        $this->assertSame('pending', $order->payment_status);

        $this->assertSame($orderAmount, $order->total_minor);
        $this->assertSame($paymentAmount, $payment->amount_minor);
        $this->assertSame($attemptAmount, $attempt->amount_minor);

        $this->assertSame($orderCurrency, $order->currency);
        $this->assertSame($paymentCurrency, $payment->currency);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    #[DataProvider('invalidVerificationTimestamps')]
    public function test_invalid_verification_timestamp_prevents_evidence_persistence(
        ?int $startedOffset,
        ?int $completedOffset,
        int $queriedOffset
    ): void {
        $now = CarbonImmutable::now()->startOfSecond();

        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Processing,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $attempt = PaymentAttempt::factory()->for($payment)->create([
            'attempt_number' => 1,
            'provider' => PaymentProvider::Mpesa,
            'provider_reference' => 'TEST_CHECKOUT_REQUEST_ID',
            'amount_minor' => $payment->amount_minor,
            'status' => PaymentAttemptStatus::Cancelled,
            'failure_code' => '1032',
            'started_at' => $startedOffset === null
                ? null
                : $now->addSeconds($startedOffset),
            'completed_at' => $completedOffset === null
                ? null
                : $now->addSeconds($completedOffset),
        ]);

        $result = new PaymentVerificationResult(
            provider: PaymentProvider::Mpesa,
            providerReference: $attempt->provider_reference,
            status: PaymentVerificationStatus::NotPaid,
            queriedAt: $now->addSeconds($queriedOffset),
            resultCode: '1032',
            resultDescription: 'Payment cancelled.',
            payload: [
                'checkout_request_id' => $attempt->provider_reference,
                'result_code' => 1032,
            ],
        );

        $provider = Mockery::mock(PaymentProviderInterface::class);

        $provider->shouldReceive('provider')
            ->andReturn(PaymentProvider::Mpesa);

        $provider->shouldReceive('verifyPayment')
            ->once()
            ->with($attempt->provider_reference)
            ->andReturn($result);

        $this->app->instance(
            PaymentProviderInterface::class,
            $provider
        );

        $service = app(PaymentReconciliationService::class);

        $service->reconcile($attempt);

        $attempt->refresh();
        $payment->refresh();
        $order->refresh();

        $this->assertNull($attempt->non_payment_verified_at);
        $this->assertNull($attempt->non_payment_verification_source);
        $this->assertNull($attempt->non_payment_verification_payload);

        $this->assertSame(
            PaymentAttemptStatus::Cancelled,
            $attempt->status
        );

        $this->assertSame(
            PaymentStatus::Processing,
            $payment->status
        );

        $this->assertNull($payment->paid_at);

        $this->assertSame('pending', $order->payment_status);

        $this->assertDatabaseCount('payment_attempts', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }
}
