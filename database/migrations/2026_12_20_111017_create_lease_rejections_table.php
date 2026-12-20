<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_rejections', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->constrained('leases')
                ->restrictOnDelete();

            $table->foreignId('rejected_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('reason');
            $table->timestamp('rejected_at');
            $table->timestamps();

            $table->index(
                ['lease_id', 'rejected_at'],
                'lease_rejections_lease_date_index'
            );

            $table->index('rejected_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_rejections');
    }
};