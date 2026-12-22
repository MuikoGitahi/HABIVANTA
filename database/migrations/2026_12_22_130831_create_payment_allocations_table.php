<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('payment_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('invoice_id')
                ->constrained()
                ->restrictOnDelete();

            $table->decimal('amount', 12, 2);

            $table->foreignId('allocated_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            // Payment allocation history.
            $table->index(
                'payment_id',
                'payment_allocations_payment_index'
            );

            // Invoice allocation history.
            $table->index(
                'invoice_id',
                'payment_allocations_invoice_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};