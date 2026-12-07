<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE UNIQUE INDEX payment_attempts_one_active_per_payment
            ON payment_attempts (payment_id)
            WHERE status IN ('pending', 'processing')
        ");
    }

    public function down(): void
    {
        DB::statement('
            DROP INDEX IF EXISTS payment_attempts_one_active_per_payment
        ');
    }
};
