
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedBigInteger('payment_reversal_id');

            $table->decimal('amount', 12, 2);

            $table->string('refund_method', 30);

            $table->string('refund_reference', 100)->nullable();

            $table->timestampTz('refunded_at');

            $table->text('notes')->nullable();

            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            // Allows downstream tables to enforce organization consistency.
            $table->unique(
                ['id', 'organization_id'],
                'payment_refunds_id_org_unique'
            );

            // Enforce payment reversal and organization consistency.
            $table->foreign(
                ['payment_reversal_id', 'organization_id'],
                'payment_refunds_reversal_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_reversals')->restrictOnDelete();

            // Organization-scoped refund reference uniqueness.
            $table->unique(
                ['organization_id', 'refund_method', 'refund_reference'],
                'payment_refunds_org_method_reference_unique'
            );

            $table->index(
                ['payment_reversal_id', 'organization_id'],
                'payment_refunds_reversal_org_index'
            );

            $table->index(
                ['organization_id', 'refunded_at'],
                'payment_refunds_org_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
