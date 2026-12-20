<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('name');
            $table->string('property_type');

            $table->text('description')->nullable();

            $table->string('address_line')->nullable();
            $table->string('town')->nullable();
            $table->string('county')->nullable();
            $table->string('country', 100)->default('Kenya');

            $table->string('status')->default('active');

            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'property_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('properties');
    }
};
