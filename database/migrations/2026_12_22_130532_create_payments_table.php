<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();

            // Organization and tenant ownership.
            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('tenant_id')
                ->constrained()
                ->restrictOnDelete();

            // Payment identification.
            $table->string('payment_number', 30);

            // Financial information.
            $table->decimal('amount', 12, 2);

            $table->char('currency', 3)->default('KES');

            // How the payment was received.
            $table->string('payment_method', 30);

            $table->string('transaction_reference', 100)->nullable();

            // Actual payer, if different from the tenant.
            $table->string('payer_name')->nullable();

            $table->date('payment_date');

            // Additional information.
            $table->text('notes')->nullable();

            // Staff audit attribution.
            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            // Payment numbers must be unique within an organization.
            $table->unique(
                ['organization_id', 'payment_number'],
                'payments_org_number_unique'
            );

            // Common organization-scoped lookup indexes.
            $table->index(
                ['organization_id', 'tenant_id'],
                'payments_org_tenant_index'
            );

            $table->index(
                ['organization_id', 'payment_date'],
                'payments_org_date_index'
            );

            $table->index(
                ['organization_id', 'transaction_reference'],
                'payments_org_reference_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};