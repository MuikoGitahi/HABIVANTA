<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refund_corrections', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedBigInteger('payment_refund_id');

            $table->decimal('amount', 12, 2);

            $table->text('reason');

            $table->timestampTz('corrected_at');

            $table->foreignId('recorded_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            // Allows downstream tables to enforce organization consistency.
            $table->unique(
                ['id', 'organization_id'],
                'payment_refund_corrections_id_org_unique'
            );

            // Enforce refund and organization consistency.
            $table->foreign(
                ['payment_refund_id', 'organization_id'],
                'payment_refund_corrections_refund_org_fk'
            )->references(
                ['id', 'organization_id']
            )->on('payment_refunds')->restrictOnDelete();

            $table->index(
                ['payment_refund_id', 'organization_id'],
                'payment_refund_corrections_refund_org_index'
            );

            $table->index(
                ['organization_id', 'corrected_at'],
                'payment_refund_corrections_org_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_corrections');
    }
};