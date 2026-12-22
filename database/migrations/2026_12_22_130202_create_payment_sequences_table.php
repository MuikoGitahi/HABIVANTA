<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_sequences', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained()
                ->restrictOnDelete();

            $table->unsignedSmallInteger('year');

            $table->unsignedInteger('last_number')->default(0);

            $table->timestamps();

            $table->unique(
                ['organization_id', 'year'],
                'payment_sequences_org_year_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_sequences');
    }
};