<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();

            $table->foreignId('property_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('unit_number');
            $table->string('unit_type');

            $table->string('floor')->nullable();

            // Residential details; nullable for commercial spaces.
            $table->unsignedTinyInteger('bedrooms')->nullable();
            $table->unsignedTinyInteger('bathrooms')->nullable();

            $table->decimal('area_sqm', 10, 2)->nullable();

            // Default advertised rent and deposit requirement.
            // Actual agreed amounts will be recorded in leases.
            $table->decimal('market_rent', 12, 2)->nullable();
            $table->decimal('deposit_required', 12, 2)->nullable();

            $table->string('status')->default('available');

            $table->text('description')->nullable();

            $table->timestamps();

            // Unit numbers must be unique within each property.
            $table->unique(['property_id', 'unit_number']);

            $table->index(['property_id', 'status']);
            $table->index(['property_id', 'unit_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
