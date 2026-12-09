<?php

namespace App\Services\Payments\DTOs;

use App\Enums\PaymentProvider;
use App\Enums\PaymentVerificationStatus;
use Carbon\CarbonImmutable;

final readonly class PaymentVerificationResult
{
    public function __construct(
        public PaymentProvider $provider,
        public string $providerReference,
        public PaymentVerificationStatus $status,
        public CarbonImmutable $queriedAt,
        public ?string $resultCode = null,
        public ?string $resultDescription = null,
        public array $payload = [],
    ) {}
}
