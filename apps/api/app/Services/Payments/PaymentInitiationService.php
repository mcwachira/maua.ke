<?php

namespace App\Services\Payments;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTransactionType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Payments\Mpesa\MpesaStkPushService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

class PaymentInitiationService
{
    public function __construct(
        private readonly MpesaStkPushService $stkPushService
    ) {}

    public function initiate(
        User $user,
        PaymentAttempt $attempt,
        string $phoneNumber
    ): PaymentAttempt {
        // The reservation must commit before the external request.
        // Do not allow callers to wrap this service in a transaction.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException(
                'Payment initiation cannot run inside a database transaction.'
            );
        }

        // Retrieve fresh database records before authentication.
        [$order, $payment, $attempt] = $this->loadContext(
            $attempt->id
        );

        $this->assertEligible(
            $user,
            $order,
            $payment,
            $attempt
        );

        // Never accept the payment amount from the frontend.
        $amountMinor = $attempt->amount_minor;

        // Generate a short, deterministic account reference.
        $accountReference = 'A'.$attempt->id;

        $reserved = false;

        try {
            $response = $this->stkPushService->initiate(
                $phoneNumber,
                $amountMinor,
                $accountReference,
                function (array $evidence) use (
                    $user,
                    $order,
                    $payment,
                    $attempt,
                    $amountMinor,
                    &$reserved
                ): void {
                    // Atomically reserve the submission.
                    DB::transaction(function () use (
                        $user,
                        $order,
                        $payment,
                        $attempt,
                        $amountMinor,
                        $evidence
                    ): void {
                        [
                            $lockedOrder,
                            $lockedPayment,
                            $lockedAttempt,
                        ] = $this->loadContext(
                            $attempt->id,
                            lock: true
                        );

                        // Revalidate after request preparation.
                        $this->assertEligible(
                            $user,
                            $lockedOrder,
                            $lockedPayment,
                            $lockedAttempt
                        );

                        // Ensure the prepared request still matches
                        // the original financial records.
                        if (
                            $lockedOrder->id !== $order->id
                            || $lockedPayment->id !== $payment->id
                            || $lockedAttempt->amount_minor !== $amountMinor
                            || $evidence['Amount'] !== intdiv(
                                $amountMinor,
                                100
                            )
                        ) {
                            throw ValidationException::withMessages([
                                'payment' => 'Payment details changed before submission.',
                            ]);
                        }

                        // Persist the reservation before making
                        // the external payment initiation request.
                        $lockedAttempt->status =
                            PaymentAttemptStatus::Processing;

                        $lockedAttempt->started_at = now();

                        $lockedAttempt->request_payload = $evidence;

                        $lockedAttempt->save();

                        $lockedPayment->status =
                            PaymentStatus::Processing;

                        $lockedPayment->save();

                        // Record the start of submission.
                        $lockedPayment->transactions()->create([
                            'payment_attempt_id' => $lockedAttempt->id,
                            'type' => PaymentTransactionType::Initiated,
                            'provider_reference' => null,
                            'amount_minor' => $amountMinor,
                            'currency' => $lockedPayment->currency,
                            'metadata' => [
                                'stage' => 'submission_reserved',
                                'account_reference' => $evidence['AccountReference'],
                            ],
                        ]);
                    });

                    // Only permit the HTTP request after commit.
                    $reserved = true;
                }
            );

            // The provider accepted the request.
            // This is not confirmation that money was received.
            return $this->recordAcceptedSubmission(
                $attempt->id,
                $accountReference,
                $response
            );
        } catch (Throwable $exception) {
            // Validation, authentication or reservation failed
            // before the STK request was submitted.
            if (! $reserved) {
                throw $exception;
            }

            // A request may already have reached Safaricom.
            // Never reset the attempt to Pending or resend it.
            try {
                $this->recordUnknownSubmission(
                    $attempt->id,
                    $accountReference
                );
            } catch (Throwable) {
                // The original reservation remains durable even
                // if the additional failure record cannot be saved.
                throw new RuntimeException(
                    'M-Pesa STK Push outcome is unknown; submission record requires review.'
                );
            }

            throw new RuntimeException(
                'M-Pesa STK Push outcome is unknown.'
            );
        }
    }

    /**
     * Load fresh financial records using the established lock order.
     *
     * @return array{Order, Payment, PaymentAttempt}
     */
    private function loadContext(
        int $attemptId,
        bool $lock = false
    ): array {
        // Identify the parent records without acquiring locks
        // in the wrong order.
        $attempt = PaymentAttempt::query()->findOrFail(
            $attemptId
        );

        $payment = Payment::query()->findOrFail(
            $attempt->payment_id
        );

        $orderQuery = Order::query();

        if ($lock) {
            $orderQuery->lockForUpdate();
        }

        $order = $orderQuery->findOrFail(
            $payment->order_id
        );

        // Load or lock the payment second.
        $paymentQuery = $order->payment()
            ->whereKey($payment->id);

        if ($lock) {
            $paymentQuery->lockForUpdate();
        }

        $payment = $paymentQuery->firstOrFail();

        // Load or lock the attempt third.
        $attemptQuery = $payment->attempts()
            ->whereKey($attemptId);

        if ($lock) {
            $attemptQuery->lockForUpdate();
        }

        $attempt = $attemptQuery->firstOrFail();

        return [$order, $payment, $attempt];
    }

    /**
     * Confirm that an attempt is eligible for its first submission.
     */
    private function assertEligible(
        User $user,
        Order $order,
        Payment $payment,
        PaymentAttempt $attempt
    ): void {
        if ($order->user_id !== $user->id) {
            throw new AuthorizationException(
                'You are not authorized to pay for this order.'
            );
        }

        if (
            $order->status !== 'pending'
            || $order->payment_status !== 'pending'
        ) {
            throw ValidationException::withMessages([
                'order' => 'This order is not eligible for payment.',
            ]);
        }

        if (
            $payment->status !== PaymentStatus::Pending
            || $payment->paid_at !== null
            || (
                $payment->expires_at !== null
                && $payment->expires_at->lessThanOrEqualTo(now())
            )
        ) {
            throw ValidationException::withMessages([
                'payment' => 'This payment is not eligible for submission.',
            ]);
        }

        if (
            $payment->method !== PaymentMethod::Mpesa
            || $payment->provider !== PaymentProvider::Mpesa
            || $attempt->provider !== PaymentProvider::Mpesa
            || $payment->currency !== 'KES'
            || $order->currency !== 'KES'
        ) {
            throw ValidationException::withMessages([
                'payment' => 'Unsupported payment configuration.',
            ]);
        }

        if (
            $order->total_minor <= 0
            || $payment->amount_minor !== $order->total_minor
            || $attempt->amount_minor !== $payment->amount_minor
            || $attempt->amount_minor % 100 !== 0
        ) {
            throw ValidationException::withMessages([
                'payment' => 'The payment amount is invalid.',
            ]);
        }

        // Only allow an untouched first attempt.
        if (
            $attempt->attempt_number !== 1
            || $attempt->status !== PaymentAttemptStatus::Pending
            || $attempt->provider_reference !== null
            || $attempt->started_at !== null
            || $attempt->completed_at !== null
            || $attempt->request_payload !== null
            || $attempt->response_payload !== null
            || $attempt->failure_code !== null
            || $attempt->failure_message !== null
            || $attempt->non_payment_verified_at !== null
        ) {
            throw ValidationException::withMessages([
                'attempt' => 'This payment attempt is not eligible for submission.',
            ]);
        }

        // Retry support is not enabled yet.
        if (
            $payment->attempts()
                ->where('id', '<>', $attempt->id)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'attempt' => 'This payment has other attempts.',
            ]);
        }

        // A first, unsubmitted attempt must not already have
        // payment transaction history.
        if ($payment->transactions()->exists()) {
            throw ValidationException::withMessages([
                'payment' => 'This payment has existing transaction history.',
            ]);
        }
    }

    /**
     * Persist the provider's acceptance evidence.
     */
    private function recordAcceptedSubmission(
        int $attemptId,
        string $accountReference,
        array $response
    ): PaymentAttempt {
        return DB::transaction(function () use (
            $attemptId,
            $accountReference,
            $response
        ): PaymentAttempt {
            [, $payment, $attempt] = $this->loadContext(
                $attemptId,
                lock: true
            );

            $this->assertReservedSubmission(
                $attempt,
                $accountReference
            );

            // The database uniqueness constraint prevents
            // a checkout reference from belonging to two attempts.
            $attempt->provider_reference =
                $response['CheckoutRequestID'];

            $attempt->response_payload = [
                'MerchantRequestID' => $response['MerchantRequestID'],
                'CheckoutRequestID' => $response['CheckoutRequestID'],
                'ResponseCode' => '0',
            ];

            $attempt->save();

            // Record provider acceptance, not financial capture.
            $payment->transactions()->create([
                'payment_attempt_id' => $attempt->id,
                'type' => PaymentTransactionType::Processing,
                'provider_reference' => $attempt->provider_reference,
                'amount_minor' => $attempt->amount_minor,
                'currency' => $payment->currency,
                'metadata' => [
                    'stage' => 'provider_accepted',
                    'merchant_request_id' => $response['MerchantRequestID'],
                ],
            ]);

            return $attempt;
        });
    }

    /**
     * Preserve an unresolved submission after an uncertain outcome.
     */
    private function recordUnknownSubmission(
        int $attemptId,
        string $accountReference
    ): void {
        DB::transaction(function () use (
            $attemptId,
            $accountReference
        ): void {
            [, , $attempt] = $this->loadContext(
                $attemptId,
                lock: true
            );

            // Never overwrite an outcome recorded by another process.
            if (
                $attempt->status !== PaymentAttemptStatus::Processing
                || $attempt->provider_reference !== null
                || $attempt->response_payload !== null
                || $attempt->started_at === null
                || ($attempt->request_payload['AccountReference'] ?? null)
                !== $accountReference
            ) {
                return;
            }

            $attempt->failure_code = 'submission_unknown';

            $attempt->failure_message =
                'M-Pesa STK Push outcome is unknown.';

            $attempt->save();
        });
    }

    /**
     * Verify that the attempt still represents our reservation.
     */
    private function assertReservedSubmission(
        PaymentAttempt $attempt,
        string $accountReference
    ): void {
        if (
            $attempt->provider !== PaymentProvider::Mpesa
            || $attempt->status !== PaymentAttemptStatus::Processing
            || $attempt->provider_reference !== null
            || $attempt->response_payload !== null
            || $attempt->started_at === null
            || $attempt->completed_at !== null
            || ($attempt->request_payload['AccountReference'] ?? null)
            !== $accountReference
        ) {
            throw new RuntimeException(
                'The payment submission reservation has changed.'
            );
        }
    }
}
