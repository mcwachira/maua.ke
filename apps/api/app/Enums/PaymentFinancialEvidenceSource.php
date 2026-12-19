<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentFinancialEvidenceSource: string
{
    case AuthenticatedProviderApi = 'authenticated_provider_api';

    case AuthenticatedMerchantStatement = 'authenticated_merchant_statement';
}
