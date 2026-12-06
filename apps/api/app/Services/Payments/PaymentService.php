<?php

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function getOrCreatePayment(
        User $user,
        Order $order,
        PaymentMethod $method,
        PaymentProvider $provider): Payment
    {
        return DB::transaction(function () use ($user, $order, $method, $provider) {

            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->user_id !== $user->id) {
                throw new AuthorizationException(
                    'You are not authorized to pay for this order.'
                );
            }

            if ($order->status !== 'pending' || $order->payment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => 'This order is not eligible for payment.',
                ]);
            }

            if ($order->total_minor <= 0) {
                throw ValidationException::withMessages([
                    'order' => 'The order total must be greater than zero.',
                ]);
            }
            if (
                $method !== PaymentMethod::Mpesa
                || $provider !== PaymentProvider::Mpesa
                || $order->currency !== 'KES'
            ) {
                throw ValidationException::withMessages([
                    'payment' => 'Unsupported payment configuration.',
                ]);
            }

            $payment = $order->payment()->first();

            if ($payment !== null) {
                if (
                    $payment->status !== PaymentStatus::Pending
                    || $payment->amount_minor !== $order->total_minor
                    || $payment->currency !== $order->currency
                    || $payment->method !== $method
                    || $payment->provider !== $provider
                ) {
                    throw ValidationException::withMessages([
                        'payment' => 'The existing payment is not eligible for this request.',
                    ]);
                }

                return $payment;
            }

            return $order->payment()->create([
                'reference' => 'PAY-'.Str::upper(Str::random(24)),
                'amount_minor' => $order->total_minor,
                'currency' => $order->currency,
                'status' => PaymentStatus::Pending,
                'method' => $method,
                'provider' => $provider,
                'paid_at' => null,
                'expires_at' => null,
            ]);

        });
    }
}
