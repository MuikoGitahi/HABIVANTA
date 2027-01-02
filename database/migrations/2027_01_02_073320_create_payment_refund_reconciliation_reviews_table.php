<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refund_reconciliation_reviews', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedBigInteger('payment_refund_recovery_reconciliation_id');

            $table->unsignedInteger('reconciliation_revision');

            $table->string('review_result', 30);

            $table->text('review_notes')->nullable();

            $table->foreignId('reviewed_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestampTz('reviewed_at');

            $table->timestampTz('created_at');

            $table->unique(
                ['id', 'organization_id'],
                'prrr_reviews_id_org_unique'
            );

            $table->foreign(
                ['payment_refund_recovery_reconciliation_id', 'organization_id'],
                'prrr_reviews_reconciliation_org_fk'
            )
                ->references(['id', 'organization_id'])
                ->on('payment_refund_recovery_reconciliations')
                ->restrictOnDelete();

            $table->unique(
                [
                    'payment_refund_recovery_reconciliation_id',
                    'reconciliation_revision',
                ],
                'prrr_reviews_reconciliation_revision_unique'
            );

            $table->index(
                ['organization_id', 'reviewed_at'],
                'prrr_reviews_org_reviewed_at_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_reconciliation_reviews');
    }
};
