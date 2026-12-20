<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_cancellations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->constrained('leases')
                ->restrictOnDelete();

            $table->foreignId('cancelled_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('reason');

            $table->timestamp('cancelled_at');

            $table->timestamps();

            $table->index(
                ['lease_id', 'cancelled_at'],
                'lease_cancellations_lease_date_index'
            );

            $table->index('cancelled_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_cancellations');
    }
};