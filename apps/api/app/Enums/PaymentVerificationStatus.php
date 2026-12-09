<?php

namespace App\Enums;

enum PaymentVerificationStatus: string
{
    case Paid = 'paid';
    case NotPaid = 'not_paid';
    case Pending = 'pending';
    case Unknown = 'unknown';
}
