<?php

namespace App\Services\Payments;

use App\Enums\PaymentProvider;
use App\Models\PaymentCallback;
use App\Services\Payments\Mpesa\MpesaCallbackVerificationService;

class PaymentCallbackProcessor
{
    public function __construct(
        private readonly MpesaCallbackVerificationService $verificationService
    ) {}

    public function process(PaymentCallback $callback): void
    {
        $callback = PaymentCallback::query()
            ->findOrFail($callback->id);

        if ($callback->processed) {
            return;
        }

        if ($callback->provider !== PaymentProvider::Mpesa) {
            return;
        }

        if ($callback->event_type !== 'mpesa.stk.unverified') {
            return;
        }

        $this->verificationService->verify($callback);
    }
}
