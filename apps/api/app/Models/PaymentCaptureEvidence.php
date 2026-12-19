<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentFinancialEvidenceSource;
use App\Enums\PaymentProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Independently established financial evidence associated
 * with a captured payment transaction.
 *
 * This model represents historical financial evidence.
 *
 * Recording evidence does not independently establish
 * its authenticity or authorize payment finalization.
 */
final class PaymentCaptureEvidence extends Model
{
    protected $table = 'payment_capture_evidence';

    /**
     * Financial evidence must not be populated through
     * ordinary mass-assignment operations.
     */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'payment_transaction_id' => 'integer',

            'provider' => PaymentProvider::class,

            'amount_minor' => 'integer',

            'source' => PaymentFinancialEvidenceSource::class,

            'paid_at' => 'immutable_datetime',

            'verified_at' => 'immutable_datetime',

            'created_at' => 'immutable_datetime',

            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The captured financial transaction associated
     * with this evidence.
     */
    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }
}
