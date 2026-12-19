<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\PaymentProvider;
use App\Services\Payments\Contracts\PaymentFinancialEvidenceProviderInterface;
use InvalidArgumentException;
use LogicException;

/**
 * Registry of explicitly configured financial evidence providers.
 *
 * Provider selection must originate from trusted server-side
 * payment records.
 *
 * Registration does not establish the authenticity of an
 * individual response or authorize financial finalization.
 */
final class PaymentFinancialEvidenceProviderRegistry
{
    /**
     * @var array<string, PaymentFinancialEvidenceProviderInterface>
     */
    private readonly array $providers;

    /**
     * Providers must be explicitly registered through trusted
     * application composition.
     *
     * An empty registry intentionally disables financial
     * evidence verification for all payment providers.
     *
     * @param  array<PaymentFinancialEvidenceProviderInterface>  $providers
     */
    public function __construct(array $providers = [])
    {
        $registered = [];

        foreach ($providers as $provider) {
            if (
                ! $provider instanceof PaymentFinancialEvidenceProviderInterface
            ) {
                throw new InvalidArgumentException(
                    'Invalid financial evidence provider implementation.'
                );
            }

            $key = $provider->provider()->value;

            if (isset($registered[$key])) {
                throw new LogicException(
                    'Duplicate financial evidence provider registration.'
                );
            }

            $registered[$key] = $provider;
        }

        $this->providers = $registered;
    }

    /**
     * Resolve the evidence verifier registered for a provider.
     *
     * Missing registrations must remain unavailable.
     * Never fall back to another payment provider.
     */
    public function resolve(
        PaymentProvider $provider
    ): ?PaymentFinancialEvidenceProviderInterface {
        return $this->providers[$provider->value] ?? null;
    }
}
