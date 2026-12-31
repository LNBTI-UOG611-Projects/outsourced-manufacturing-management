<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Capacity request tracking requires PostgreSQL.');
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            ALTER TABLE iomdms.availability_requests
                ADD COLUMN requested_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                ADD COLUMN reviewed_by UUID NULL,
                ADD COLUMN reviewed_at TIMESTAMPTZ NULL,
                ADD CONSTRAINT fk_availability_requests_reviewer FOREIGN KEY (reviewed_by)
                    REFERENCES iomdms.supervisors(user_id) ON DELETE RESTRICT
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Capacity request submission and review history is forward-only.');
    }
};
