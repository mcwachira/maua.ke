<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_payment_for_unpaid_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        $payment = $service->getOrCreatePayment(
            $order->user,
            $order,
            PaymentMethod::Mpesa,
            PaymentProvider::Mpesa,
        );

        $this->assertInstanceOf(Payment::class, $payment);

        $this->assertSame($order->id, $payment->order_id);

        $this->assertSame(
            $order->total_minor,
            $payment->amount_minor
        );

        $this->assertSame($order->currency, $payment->currency);

        $this->assertSame(
            PaymentStatus::Pending,
            $payment->status
        );

        $this->assertSame(
            PaymentMethod::Mpesa,
            $payment->method
        );

        $this->assertSame(
            PaymentProvider::Mpesa,
            $payment->provider
        );

        $this->assertNotEmpty($payment->reference);

        $this->assertNull($payment->paid_at);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'amount_minor' => 400000,
            'currency' => 'KES',
            'status' => 'pending',
            'method' => 'mpesa',
            'provider' => 'mpesa',
        ]);

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_repeated_requests_return_existing_payment(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        $firstPayment = $service->getOrCreatePayment(
            $order->user,
            $order,
            PaymentMethod::Mpesa,
            PaymentProvider::Mpesa,
        );
        $secondPayment = $service->getOrCreatePayment(
            $order->user,
            $order,
            PaymentMethod::Mpesa,
            PaymentProvider::Mpesa,
        );

        $this->assertSame($firstPayment->id, $secondPayment->id);

        $this->assertSame(
            $firstPayment->reference,
            $secondPayment->reference
        );

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_user_cannot_create_payment_for_another_users_order(): void
    {
        $owner = User::factory()->create();
        $anotherUser = User::factory()->create();

        $order = Order::factory()->create([
            'user_id' => $owner->id,
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $anotherUser,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );
            $this->fail('An unauthorized use was allowed to create a payment');
        } catch (AuthorizationException $exception) {
            $this->assertSame(
                'You are not authorized to pay for this order.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cannot_create_payment_for_already_paid_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'paid',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'A payment was allowed for an already paid order.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This order is not eligible for payment.'],
                $exception->errors()['order']
            );
        }

        $this->assertDatabaseCount('payments', 0);

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );
    }

    public function test_cannot_create_payment_for_cancelled_order(): void
    {
        $order = Order::factory()->create([
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'A payment was allowed for a cancelled order.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['This order is not eligible for payment.'],
                $exception->errors()['order']
            );
        }

        $this->assertDatabaseCount('payments', 0);

        $this->assertSame(
            'cancelled',
            $order->fresh()->status
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_cannot_create_payment_for_order_with_zero_total(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'subtotal_minor' => 0,
            'delivery_fee_minor' => 0,
            'discount_minor' => 0,
            'total_minor' => 0,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa
            );
            $this->fail(
                'A payment was allowed for an order with zero total.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The order total must be greater than zero.'],
                $exception->errors()['order']
            );
        }
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cannot_create_payment_with_unsupported_method(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Card,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'An unsupported payment method was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Unsupported payment configuration.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cannot_create_payment_with_unsupported_provider(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Paystack,
            );

            $this->fail(
                'An unsupported payment provider was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Unsupported payment configuration.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cannot_create_payment_with_unsupported_currency(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'USD',
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'An unsupported payment currency was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Unsupported payment configuration.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cannot_reuse_payment_with_mismatched_amount(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount_minor' => 200000,
            'currency' => 'KES',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'A payment with an incorrect amount was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The existing payment is not eligible for this request.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(
            200000,
            $payment->fresh()->amount_minor
        );
    }

    public function test_cannot_reuse_already_paid_payment(): void
    {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount_minor' => $order->total_minor,
            'currency' => 'KES',
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
            'paid_at' => now(),
        ]);

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'An already paid payment was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The existing payment is not eligible for this request.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(
            PaymentStatus::Paid,
            $payment->fresh()->status
        );

        $this->assertNotNull(
            $payment->fresh()->paid_at
        );
    }

    public static function mismatchedPaymentConfigurations(): array
    {
        return [
            'mismatched currency' => [
                ['currency' => 'USD'],
            ],
            'mismatched method' => [
                ['method' => PaymentMethod::Card],
            ],
            'mismatched provider' => [
                ['provider' => PaymentProvider::Paystack],
            ],
        ];
    }

    #[DataProvider('mismatchedPaymentConfigurations')]
    public function test_cannot_reuse_payment_with_mismatched_configuration(
        array $overrides
    ): void {
        $order = Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_minor' => 400000,
            'currency' => 'KES',
        ]);

        $payment = Payment::factory()->create(array_merge([
            'order_id' => $order->id,
            'amount_minor' => $order->total_minor,
            'currency' => 'KES',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::Mpesa,
            'provider' => PaymentProvider::Mpesa,
        ], $overrides));

        $service = app(PaymentService::class);

        try {
            $service->getOrCreatePayment(
                $order->user,
                $order,
                PaymentMethod::Mpesa,
                PaymentProvider::Mpesa,
            );

            $this->fail(
                'A payment with an invalid configuration was accepted.'
            );
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['The existing payment is not eligible for this request.'],
                $exception->errors()['payment']
            );
        }

        $this->assertDatabaseCount('payments', 1);

        foreach ($overrides as $attribute => $value) {
            $this->assertSame(
                $value,
                $payment->fresh()->{$attribute}
            );
        }
    }
}
