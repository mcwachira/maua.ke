<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->timestamp('non_payment_verified_at')
                ->nullable();

            $table->string('non_payment_verification_source', 50)
                ->nullable();

            $table->jsonb('non_payment_verification_payload')
                ->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->dropColumn([
                'non_payment_verified_at',
                'non_payment_verification_source',
                'non_payment_verification_payload',
            ]);
        });
    }
};
