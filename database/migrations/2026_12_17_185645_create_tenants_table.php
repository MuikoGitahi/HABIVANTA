<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('tenant_type', 20);

            // Individual tenant details.
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();

            // Business tenant details.
            $table->string('business_name')->nullable();
            $table->string('contact_person')->nullable();

            // Contact information.
            $table->string('email')->nullable();
            $table->string('phone', 30);
            $table->string('alternate_phone', 30)->nullable();

            // Additional information.
            $table->text('address')->nullable();
            $table->text('notes')->nullable();

            $table->string('status', 20)->default('active');

            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'tenant_type']);
            $table->index(['organization_id', 'phone']);
            $table->index(['organization_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};