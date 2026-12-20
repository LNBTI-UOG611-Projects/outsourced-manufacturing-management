<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        DB::statement('LOCK TABLE iomdms.supervisor_zone_assignments IN ACCESS EXCLUSIVE MODE');
        $invalid = DB::table('iomdms.supervisor_zone_assignments')->where('status', 'scheduled')->whereNull('renewed_from_assignment_id')->pluck('assignment_id');
        if ($invalid->isNotEmpty()) {
            throw new RuntimeException('Scheduled ordinary assignments require review: '.$invalid->implode(', '));
        }
        DB::unprepared("ALTER TABLE iomdms.supervisor_zone_assignments
            DROP CONSTRAINT ck_supervisor_zone_assignments_status,
            ADD CONSTRAINT ck_supervisor_zone_assignments_status CHECK (status IN ('active', 'scheduled', 'ended', 'cancelled')),
            ADD CONSTRAINT ck_supervisor_zone_assignments_scheduled_renewal CHECK (status <> 'scheduled' OR renewed_from_assignment_id IS NOT NULL)");
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only renewal status migration; preserve scheduled renewal history.');
    }
};
