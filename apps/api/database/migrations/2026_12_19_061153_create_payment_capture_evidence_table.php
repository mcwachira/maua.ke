<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'payment_capture_evidence',
            function (Blueprint $table): void {
                $table->id();

                /*
                 * One independently verified evidence record
                 * may be associated with a capture transaction.
                 *
                 * Prevent deletion of the transaction while
                 * its financial evidence remains recorded.
                 */
                $table->foreignId('payment_transaction_id')
                    ->constrained('payment_transactions')
                    ->restrictOnDelete();

                $table->unique(
                    'payment_transaction_id',
                    'capture_evidence_transaction_unique'
                );

                /*
                 * Provider identity and environment.
                 */
                $table->string('provider', 30);

                $table->string('environment', 20);

                /*
                 * Original provider payment attempt reference.
                 */
                $table->string('provider_reference', 150);

                /*
                 * Independently established financial
                 * transaction identifier.
                 */
                $table->string(
                    'provider_transaction_reference',
                    150
                );

                /*
                 * Receiving merchant account established
                 * by the trusted verification source.
                 */
                $table->string('merchant_account', 150);

                /*
                 * Independently established financial amount.
                 */
                $table->unsignedBigInteger('amount_minor');

                $table->char('currency', 3);

                /*
                 * Origin of the financial evidence.
                 */
                $table->string('source', 50);

                /*
                 * Provider-recorded payment completion time
                 * and independent verification time.
                 */
                $table->timestampTz('paid_at', 6);

                $table->timestampTz('verified_at', 6);

                $table->timestampsTz(6);

                /*
                 * A financial transaction identity must not
                 * be reused to authorize another capture.
                 *
                 * Merchant identity is deliberately excluded
                 * from this uniqueness scope.
                 */
                $table->unique(
                    [
                        'provider',
                        'environment',
                        'provider_transaction_reference',
                    ],
                    'capture_evidence_identity_unique'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_capture_evidence');
    }
};
