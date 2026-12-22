<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocation_reversals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('payment_reversal_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('payment_allocation_id')
                ->constrained()
                ->restrictOnDelete();

            $table->decimal('amount', 12, 2);

            $table->timestamps();

            // Reversal allocation history.
            $table->index(
                'payment_reversal_id',
                'payment_allocation_reversals_reversal_index'
            );

            // Track cumulative releases against an original allocation.
            $table->index(
                'payment_allocation_id',
                'payment_allocation_reversals_allocation_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocation_reversals');
    }
};