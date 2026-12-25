
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_activations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->constrained('leases')
                ->restrictOnDelete();

            $table->foreignId('activated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('activated_at');
            $table->date('possession_date');
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['lease_id', 'activated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_activations');
    }
};
