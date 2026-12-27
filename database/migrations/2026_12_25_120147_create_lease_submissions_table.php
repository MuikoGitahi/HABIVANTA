<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_submissions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->constrained('leases')
                ->restrictOnDelete();

            $table->foreignId('submitted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('submitted_at');

            $table->timestamps();

            $table->index(
                ['lease_id', 'submitted_at'],
                'lease_submissions_lease_date_index'
            );

            $table->index('submitted_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_submissions');
    }
};
