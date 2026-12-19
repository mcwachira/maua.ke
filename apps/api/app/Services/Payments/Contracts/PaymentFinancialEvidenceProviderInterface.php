<?php

declare(strict_types=1);

namespace App\Services\Payments\Contracts;

use App\Enums\PaymentProvider;
use App\Models\PaymentAttempt;
use App\Services\Payments\DTOs\PaymentFinancialEvidence;

interface PaymentFinancialEvidenceProviderInterface
{
    /**
     * Identify the supported payment provider.
     */
    public function provider(): PaymentProvider;

    /**
     * Retrieve independently verified financial evidence.
     *
     * Implementations must obtain evidence from an approved,
     * authenticated server-side verification source.
     *
     * Expected financial values stored in our database must
     * not be substituted for independently established values.
     *
     * Return null when sufficient evidence cannot be established.
     *
     * External provider requests must occur outside database
     * transactions.
     */
    public function verifyFinancialEvidence(
        PaymentAttempt $attempt
    ): ?PaymentFinancialEvidence;
}
