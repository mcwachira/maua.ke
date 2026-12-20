<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Outcome of a financial finalization operation.
 *
 * These outcomes describe the operation itself and
 * must not be confused with persisted payment statuses.
 */
enum PaymentFinalizationOutcome: string
{
    case Finalized = 'finalized';

    case AlreadyFinalized = 'already_finalized';

    case VerificationUnavailable = 'verification_unavailable';

    case Unresolved = 'unresolved';

    case ReviewRequired = 'review_required';
}
