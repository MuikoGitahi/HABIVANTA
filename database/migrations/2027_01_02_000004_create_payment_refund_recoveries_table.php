<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refund_recoveries', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedBigInteger('payment_refund_correction_id');

            $table->decimal('amount', 12, 2);

            $table->string('recovery_method', 30);

            $table->string('recovery_reference', 100)->nullable();

            $table->timestampTz('recovered_at');

            $table->text('notes')->nullable();

            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            // Allows downstream tables to enforce organization consistency.
            $table->unique(
                ['id', 'organization_id'],
                'payment_refund_recoveries_id_org_unique'
            );

            // Enforce correction and organization consistency.
            $table->foreign(
                ['payment_refund_correction_id', 'organization_id'],
                'payment_refund_recoveries_correction_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_refund_corrections')->restrictOnDelete();

            // Organization-scoped recovery reference uniqueness.
            $table->unique(
                ['organization_id', 'recovery_method', 'recovery_reference'],
                'payment_refund_recoveries_org_method_reference_unique'
            );

            $table->index(
                ['payment_refund_correction_id', 'organization_id'],
                'payment_refund_recoveries_correction_org_index'
            );

            $table->index(
                ['organization_id', 'recovered_at'],
                'payment_refund_recoveries_org_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_recoveries');
    }
};
