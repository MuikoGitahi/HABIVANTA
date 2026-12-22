<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reversals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('payment_id')
                ->constrained()
                ->restrictOnDelete();

            // Total amount reversed.
            $table->decimal('amount', 12, 2);

            // Portion reversed from unallocated payment funds.
            $table->decimal('unallocated_amount', 12, 2)->default(0);

            // Mandatory explanation for the reversal.
            $table->text('reason');

            // Optional external refund reference.
            $table->string('refund_reference', 100)->nullable();

            // Staff audit attribution.
            $table->foreignId('reversed_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('reversed_at');

            $table->timestamps();

            // Payment reversal history.
            $table->index(
                ['payment_id', 'reversed_at'],
                'payment_reversals_payment_date_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reversals');
    }
};