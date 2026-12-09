<?php

namespace Tests\Feature;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payments\PaymentAttemptService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentAttemptServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_first_payment_attempt(): void
    {
        // Create the customer.
        $user = User::factory()->create();

        // Create an unpaid order belonging to the customer.
        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        // Create the payment obligation for the order.
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        // Resolve the service from Laravel's container.
        $service = app(PaymentAttemptService::class);

        // Create the first payment attempt.
        $attempt = $service->createAttempt($user, $payment);

        // Verify the returned model.
        $this->assertInstanceOf(PaymentAttempt::class, $attempt);

        // Verify the attempt belongs to the correct payment.
        $this->assertSame($payment->id, $attempt->payment_id);

        // The first attempt must be numbered 1.
        $this->assertSame(1, $attempt->attempt_number);

        // Financial information must come from the payment.
        $this->assertSame($payment->amount_minor, $attempt->amount_minor);
        $this->assertSame($payment->provider, $attempt->provider);

        // No provider request has been made yet.
        $this->assertSame(PaymentAttemptStatus::Pending, $attempt->status);
        $this->assertNull($attempt->provider_reference);
        $this->assertNull($attempt->started_at);
        $this->assertNull($attempt->completed_at);

        // Verify that the attempt was persisted.
        $this->assertDatabaseCount('payment_attempts', 1);

        $this->assertDatabaseHas('payment_attempts', [
            'payment_id' => $payment->id,
            'attempt_number' => 1,
            'amount_minor' => 400000,
            'provider' => 'mpesa',
            'status' => 'pending',
        ]);

        // Creating an attempt must not mark the payment as paid.
        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_user_cannot_create_attempt_for_another_users_payment(): void
    {

        // create two different customer

        $owner = User::factory()->create();
        $anotherUser = User::factory()->create();

        // creating an order belonging to the first customer

        $order = Order::factory()->for($owner)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        // Create a valid payment for the owner's order.
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        try {
            // Another customer attempts to initiate payment.
            $service->createAttempt($anotherUser, $payment);

            $this->fail('Expected an authorization exception.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(
                'You are not authorized to pay for this order.',
                $exception->getMessage()
            );
        }

        // No unauthorized payment attempt should exist.
        $this->assertDatabaseCount('payment_attempts', 0);

        // The original payment must remain unchanged.
        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_cannot_create_attempt_for_already_paid_order(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'paid',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);

            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This order is not eligible for payment.'],
                $exception->errors()['order']
            );
        }

        $this->assertDatabaseCount('payment_attempts', 0);

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );
    }

    public function test_cannot_create_attempt_for_cancelled_order(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);

            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This order is not eligible for payment.'],
                $exception->errors()['order']
            );
        }

        $this->assertDatabaseCount('payment_attempts', 0);

        $this->assertSame(
            'cancelled',
            $order->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );
    }

    public function test_cannot_create_attempt_for_already_paid_payment(): void
    {
        $user = User::factory()->create();

        // Keep the order eligible to isolate payment-level validation.

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);
        // The payment has already been completed.
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => now(),
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This payment is not eligible for a new attempt.'],
                $exception->errors()['payment']
            );
        }
        $this->assertDatabaseCount('payment_attempts', 0);

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertNotNull($payment->fresh()->paid_at);
    }

    public function test_cannot_create_attempt_for_expired_payment(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => now()->subMinute(),
        ]);
        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);

            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This payment is not eligible for a new attempt.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payment_attempts', 0);

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );

        $this->assertTrue(
            $payment->fresh()->expires_at->isPast()
        );
    }

    public function test_cannot_create_attempt_for_payment_with_paid_at_timestamp(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        // Simulate an inconsistent payment record
        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => now(),
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This payment is not eligible for a new attempt.'],
                $exception->errors()['payment']
            );
        }
        $this->assertDatabaseCount('payment_attempts', 0);

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );

        $this->assertNotNull($payment->fresh()->paid_at);
    }

    public function test_cannot_create_attempt_when_pending_attempt_exists(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        $service = app(PaymentAttemptService::class);

        // Create the first payment attempt.
        $firstAttempt = $service->createAttempt($user, $payment);

        try {
            // Simulate the customer initiating payment again.
            $service->createAttempt($user, $payment);

            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This payment already has an attempt.'],
                $exception->errors()['payment']
            );
        }

        // Only one payment attempt should exist.
        $this->assertDatabaseCount('payment_attempts', 1);

        // The original attempt must remain unchanged.
        $this->assertSame(
            PaymentAttemptStatus::Pending,
            $firstAttempt->fresh()->status
        );

        $this->assertSame(
            1,
            $firstAttempt->fresh()->attempt_number
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_cannot_create_attempt_when_processing_attempt_exists(): void
    {
        $user = User::factory()->create();

        $order = Order::factory()->for($user)->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->for($order)->create([
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => null,
            'expires_at' => null,
        ]);

        // Simulate an attempt already submitted to M-Pesa.
        $existingAttempt = PaymentAttempt::factory()
            ->for($payment)
            ->create([
                'attempt_number' => 1,
                'amount_minor' => $payment->amount_minor,
                'provider' => $payment->provider,
                'provider_reference' => 'test-checkout-request-id',
                'status' => PaymentAttemptStatus::Processing,
                'started_at' => now(),
                'completed_at' => null,
            ]);

        $service = app(PaymentAttemptService::class);

        try {
            $service->createAttempt($user, $payment);

            $this->fail('Expected a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This payment already has an attempt.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payment_attempts', 1);

        $this->assertSame(
            PaymentAttemptStatus::Processing,
            $existingAttempt->fresh()->status
        );

        $this->assertSame(
            'test-checkout-request-id',
            $existingAttempt->fresh()->provider_reference
        );

        $this->assertSame(
            1,
            $existingAttempt->fresh()->attempt_number
        );

        $this->assertNull(
            $existingAttempt->fresh()->completed_at
        );

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->fresh()->status
        );
    }
}
