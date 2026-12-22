<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_voidings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('invoice_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('voided_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('voided_at');

            $table->text('reason');

            $table->timestamps();

            // An invoice can only have one permanent voiding record.
            $table->unique(
                'invoice_id',
                'invoice_voidings_invoice_unique'
            );

            // Organization-scoped audit history lookups.
            $table->index(
                ['organization_id', 'voided_at'],
                'invoice_voidings_org_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_voidings');
    }
};