
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_expirations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('lease_id')
                ->unique()
                ->constrained('leases')
                ->restrictOnDelete();

            $table->timestamp('expired_at');
            $table->date('contractual_end_date');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_expirations');
    }
};
