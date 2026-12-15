<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const INDEX_NAME =
        'payment_transactions_one_capture_per_payment';

    /**
     * Enforce one captured transaction per payment.
     *
     * Maua.ke currently supports a single full payment
     * capture rather than split or partial captures.
     */
    public function up(): void
    {
        DB::statement('
            CREATE UNIQUE INDEX '.self::INDEX_NAME."
            ON payment_transactions (payment_id)
            WHERE type = 'captured'
        ");
    }

    /**
     * Remove the payment-level capture restriction.
     */
    public function down(): void
    {
        DB::statement(
            'DROP INDEX IF EXISTS '.self::INDEX_NAME
        );
    }
};
