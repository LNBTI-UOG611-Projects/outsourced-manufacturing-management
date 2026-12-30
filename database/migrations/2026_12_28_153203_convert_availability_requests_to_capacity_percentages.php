<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE iomdms.availability_requests IN ACCESS EXCLUSIVE MODE');
        if (DB::table('iomdms.availability_requests')->where('request_type', '<>', 'unavailable')->exists()) {
            throw new RuntimeException('Quantity requests cannot be converted to percentages without reviewed historical capacity evidence.');
        }
        $duplicates = DB::selectOne("SELECT 1 FROM (SELECT outside_worker_id, week_start_date FROM iomdms.availability_requests WHERE status IN ('pending', 'approved') GROUP BY outside_worker_id, week_start_date HAVING COUNT(*) > 1) AS duplicate_requests LIMIT 1");
        if ($duplicates !== null) {
            throw new RuntimeException('Resolve duplicate pending/approved Worker-week requests before migration.');
        }
        DB::statement('ALTER TABLE iomdms.availability_requests ADD COLUMN requested_capacity_percent NUMERIC(5,2)');
        DB::statement("UPDATE iomdms.availability_requests SET requested_capacity_percent = 0 WHERE request_type = 'unavailable'");
        DB::statement('ALTER TABLE iomdms.availability_requests DROP CONSTRAINT ck_availability_requests_type_qty, DROP COLUMN request_type, DROP COLUMN requested_qty, ALTER COLUMN requested_capacity_percent SET NOT NULL, ADD CONSTRAINT ck_availability_capacity_percent CHECK (requested_capacity_percent BETWEEN 0 AND 100)');
        DB::statement("CREATE UNIQUE INDEX uq_availability_worker_week_open ON iomdms.availability_requests (outside_worker_id, week_start_date) WHERE status IN ('pending', 'approved')");
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration: quantity meanings cannot be reconstructed.');
    }
};
