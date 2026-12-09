<?php

namespace App\Services\Payments\Contracts;

use App\Enums\PaymentProvider;
use App\Services\Payments\DTOs\PaymentVerificationResult;

interface PaymentProviderInterface
{
    public function provider(): PaymentProvider;

    public function verifyPayment(
        string $providerReference
    ): PaymentVerificationResult;
}
