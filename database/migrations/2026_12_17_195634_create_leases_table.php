<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leases', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();

            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();

            $table->string('lease_reference', 50);

            $table->string('lease_type', 30);
            $table->string('lease_term', 20);

            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('actual_end_date')->nullable();

            $table->timestamp('signed_at')->nullable();

            $table->decimal('rent_amount', 12, 2);
            $table->char('currency', 3)->default('KES');

            $table->string('billing_frequency', 30);
            $table->unsignedTinyInteger('rent_due_day')->default(1);
            $table->boolean('due_at_month_end')->default(false);

            $table->decimal('deposit_required', 12, 2)->default(0);

            $table->string('status', 30)->default('draft');

            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();

            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->foreignId('terminated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();

            $table->foreignId('renewed_from_lease_id')
                ->nullable()
                ->constrained('leases')
                ->nullOnDelete();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->unique(
                ['organization_id', 'lease_reference'],
                'leases_org_reference_unique'
            );

            $table->index(
                ['organization_id', 'status'],
                'leases_org_status_index'
            );

            $table->index(
                ['organization_id', 'tenant_id'],
                'leases_org_tenant_index'
            );

            $table->index(
                ['organization_id', 'unit_id'],
                'leases_org_unit_index'
            );

            $table->index(
                ['unit_id', 'status', 'start_date', 'end_date'],
                'leases_unit_availability_index'
            );

            $table->index('renewed_from_lease_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leases');
    }
};