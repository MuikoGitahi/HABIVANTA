<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CONSTRAINT_NAME = 'units_status_check';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("
            ALTER TABLE units
            ADD CONSTRAINT " . self::CONSTRAINT_NAME . "
            CHECK (status IN ('available', 'maintenance', 'inactive'))
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("
            ALTER TABLE units
            DROP CONSTRAINT " . self::CONSTRAINT_NAME . "
        ");
    }
};