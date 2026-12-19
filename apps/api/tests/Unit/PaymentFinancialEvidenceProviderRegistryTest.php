<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\PaymentProvider;
use App\Services\Payments\Contracts\PaymentFinancialEvidenceProviderInterface;
use App\Services\Payments\PaymentFinancialEvidenceProviderRegistry;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

class PaymentFinancialEvidenceProviderRegistryTest extends TestCase
{
    private function createProvider(
        PaymentProvider $provider
    ): PaymentFinancialEvidenceProviderInterface {
        $implementation = $this->createMock(
            PaymentFinancialEvidenceProviderInterface::class
        );

        $implementation->method('provider')
            ->willReturn($provider);

        $implementation->expects($this->never())
            ->method('verifyFinancialEvidence');

        return $implementation;
    }

    public function test_registry_is_empty_by_default(): void
    {
        $registry = new PaymentFinancialEvidenceProviderRegistry;

        foreach (PaymentProvider::cases() as $provider) {
            $this->assertNull(
                $registry->resolve($provider)
            );
        }
    }

    public function test_resolves_registered_provider(): void
    {
        $mpesa = $this->createProvider(
            PaymentProvider::Mpesa
        );

        $registry = new PaymentFinancialEvidenceProviderRegistry([
            $mpesa,
        ]);

        $this->assertSame(
            $mpesa,
            $registry->resolve(PaymentProvider::Mpesa)
        );
    }

    public function test_resolves_multiple_registered_providers(): void
    {
        $mpesa = $this->createProvider(
            PaymentProvider::Mpesa
        );

        $paystack = $this->createProvider(
            PaymentProvider::Paystack
        );

        $registry = new PaymentFinancialEvidenceProviderRegistry([
            $mpesa,
            $paystack,
        ]);

        $this->assertSame(
            $mpesa,
            $registry->resolve(PaymentProvider::Mpesa)
        );

        $this->assertSame(
            $paystack,
            $registry->resolve(PaymentProvider::Paystack)
        );

        $this->assertNull(
            $registry->resolve(PaymentProvider::Pesapal)
        );
    }

    public function test_does_not_fall_back_to_another_provider(): void
    {
        $mpesa = $this->createProvider(
            PaymentProvider::Mpesa
        );

        $registry = new PaymentFinancialEvidenceProviderRegistry([
            $mpesa,
        ]);

        $this->assertNull(
            $registry->resolve(PaymentProvider::Paystack)
        );

        $this->assertNull(
            $registry->resolve(PaymentProvider::Pesapal)
        );
    }

    public function test_rejects_duplicate_provider_registrations(): void
    {
        $first = $this->createProvider(
            PaymentProvider::Mpesa
        );

        $second = $this->createProvider(
            PaymentProvider::Mpesa
        );

        $this->expectException(LogicException::class);

        $this->expectExceptionMessage(
            'Duplicate financial evidence provider registration.'
        );

        new PaymentFinancialEvidenceProviderRegistry([
            $first,
            $second,
        ]);
    }

    public function test_rejects_invalid_provider_implementations(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Invalid financial evidence provider implementation.'
        );

        new PaymentFinancialEvidenceProviderRegistry([
            new stdClass,
        ]);
    }
}
