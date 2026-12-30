<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('This migration requires PostgreSQL.');
        }
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE iomdms.zones, iomdms.stocks, iomdms.route_assignments IN SHARE ROW EXCLUSIVE MODE');
        if (DB::table('iomdms.stocks')->whereRaw('extract(isodow FROM week_start_date) <> 1')->exists()
            || DB::table('iomdms.route_assignments')->whereRaw('extract(isodow FROM schedule_date) <> 1')->exists()) {
            throw new RuntimeException('Existing non-Monday stocks or journeys require review before adopting Monday deliveries.');
        }
        DB::statement('ALTER TABLE iomdms.zones DROP CONSTRAINT ck_zones_1, DROP COLUMN delivery_day');
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only migration: historical zone delivery days cannot be reconstructed.');
    }
};
