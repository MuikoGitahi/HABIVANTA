<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();

            $table->foreignId('invoice_id')
                ->constrained()
                ->restrictOnDelete();

            // Line item identification.
            $table->string('item_type', 30);
            $table->string('description');

            // Quantity and pricing.
            $table->decimal('quantity', 12, 4)->default(1);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('amount', 12, 2);

            // Rent calculation details.
            $table->string('calculation_method', 30)->nullable();

            $table->decimal('full_period_rent', 12, 2)->nullable();

            $table->unsignedSmallInteger('full_period_days')->nullable();
            $table->unsignedSmallInteger('chargeable_days')->nullable();

            $table->date('chargeable_start_date')->nullable();
            $table->date('chargeable_end_date')->nullable();

            // Original calculated amount before any manual override.
            $table->decimal('calculated_amount', 12, 2)->nullable();

            // Manual override audit information.
            $table->foreignId('overridden_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('overridden_at')->nullable();
            $table->text('override_reason')->nullable();

            $table->timestamps();

            $table->index(
                ['invoice_id', 'item_type'],
                'invoice_items_invoice_type_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};
