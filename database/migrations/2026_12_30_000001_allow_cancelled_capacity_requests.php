<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Capacity request cancellation requires PostgreSQL.');
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            ALTER TABLE iomdms.availability_requests
                DROP CONSTRAINT ck_availability_requests_status,
                ADD CONSTRAINT ck_availability_requests_status CHECK (status IN ('pending','approved','rejected','cancelled'))
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Cancelled capacity request history is forward-only.');
    }
};
