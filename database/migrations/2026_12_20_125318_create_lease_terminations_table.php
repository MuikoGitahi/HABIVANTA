<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_terminations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->constrained('leases')
                ->restrictOnDelete();

            $table->foreignId('terminated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->date('termination_date');

            $table->text('reason');

            $table->timestamp('terminated_at');

            $table->timestamps();

            $table->index(
                ['lease_id', 'termination_date'],
                'lease_terminations_lease_date_index'
            );

            $table->index('terminated_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_terminations');
    }
};