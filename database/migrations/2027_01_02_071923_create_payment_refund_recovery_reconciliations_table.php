<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refund_recovery_reconciliations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedBigInteger('payment_refund_recovery_id');

            // Original creator of this reconciliation record.
            $table->foreignId('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->decimal('amount', 12, 2);

            $table->string('reconciliation_method', 30);

            $table->string('reference', 100)->nullable();

            $table->text('evidence_notes')->nullable();

            // Draft, under_review, reconciled, or cancelled.
            $table->string('status', 20)->default('draft');

            // Incremented whenever material reconciliation details change.
            $table->unsignedInteger('revision')->default(1);

            // Populated only when reconciliation is finalized.
            $table->timestampTz('reconciled_at')->nullable();

            $table->foreignId('reconciled_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            // Populated only when a draft or under-review record is cancelled.
            $table->timestampTz('cancelled_at')->nullable();

            $table->foreignId('cancelled_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->text('cancellation_reason')->nullable();

            $table->timestamps();

            // Allows downstream tables to enforce organization consistency.
            $table->unique(
                ['id', 'organization_id'],
                'payment_refund_recovery_reconciliations_id_org_unique'
            );

            // Enforce recovery and organization consistency.
            $table->foreign(
                ['payment_refund_recovery_id', 'organization_id'],
                'payment_refund_reconciliations_recovery_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_refund_recoveries')->restrictOnDelete();

            $table->index(
                ['payment_refund_recovery_id', 'organization_id'],
                'payment_refund_reconciliations_recovery_org_index'
            );

            $table->index(
                ['organization_id', 'status'],
                'payment_refund_reconciliations_org_status_index'
            );

            $table->index(
                ['organization_id', 'reconciled_at'],
                'payment_refund_reconciliations_org_date_index'
            );

            $table->index(
                ['organization_id', 'created_by'],
                'payment_refund_reconciliations_org_creator_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_recovery_reconciliations');
    }
};
