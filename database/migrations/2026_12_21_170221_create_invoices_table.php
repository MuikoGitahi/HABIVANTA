<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();

            // Organization and source records.
            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('lease_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('tenant_id')
                ->constrained()
                ->restrictOnDelete();

            // Invoice identification.
            $table->string('invoice_number', 30);
            $table->string('invoice_type', 30)->default('rent');
            $table->string('status', 20)->default('draft');

            // Currency and billing dates.
            $table->char('currency', 3)->default('KES');
            $table->date('issue_date');
            $table->date('due_date');
            $table->date('billing_period_start');
            $table->date('billing_period_end');

            // Historical tenant information.
            $table->string('tenant_name');
            $table->string('tenant_contact_person')->nullable();
            $table->string('tenant_email')->nullable();
            $table->string('tenant_phone', 30);
            $table->text('tenant_address')->nullable();

            // Financial totals.
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);

            // Additional information.
            $table->text('notes')->nullable();

            // Audit information.
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('issued_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('issued_at')->nullable();

            $table->foreignId('voided_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();

            $table->timestamps();

            // Invoice numbers must be unique within an organization.
            $table->unique(
                ['organization_id', 'invoice_number'],
                'invoices_org_number_unique'
            );

            // Prevent duplicate invoices for the same lease and period.
            $table->unique(
                [
                    'organization_id',
                    'lease_id',
                    'billing_period_start',
                    'billing_period_end',
                    'invoice_type',
                ],
                'invoices_lease_period_unique'
            );

            // Common lookup indexes.
            $table->index(
                ['organization_id', 'status'],
                'invoices_org_status_index'
            );

            $table->index(
                ['organization_id', 'tenant_id'],
                'invoices_org_tenant_index'
            );

            $table->index(
                ['organization_id', 'issue_date'],
                'invoices_org_issue_date_index'
            );

            $table->index(
                ['organization_id', 'due_date'],
                'invoices_org_due_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
