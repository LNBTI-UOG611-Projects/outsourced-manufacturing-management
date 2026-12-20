<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        DB::statement('LOCK TABLE iomdms.supervisor_zone_assignments IN ACCESS EXCLUSIVE MODE');
        $legacy = DB::table('iomdms.supervisor_zone_assignments')
            ->whereNull('effective_to')->orWhereIn('status', ['scheduled', 'cancelled'])
            ->orderBy('assignment_id')->pluck('assignment_id')->all();
        if ($legacy !== []) {
            throw new RuntimeException('Assignment lifecycle upgrade requires a reviewed legacy data plan; missing end dates, scheduled states or cancellation evidence for assignment IDs: '.implode(', ', $legacy));
        }
        $overlaps = DB::select("SELECT a.assignment_id, b.assignment_id AS conflicting_assignment_id
            FROM iomdms.supervisor_zone_assignments a JOIN iomdms.supervisor_zone_assignments b
            ON a.assignment_id < b.assignment_id AND (a.zone_id = b.zone_id OR a.supervisor_id = b.supervisor_id)
            AND daterange(a.effective_from, a.effective_to, '[]') && daterange(b.effective_from, b.effective_to, '[]')");
        if ($overlaps !== []) {
            throw new RuntimeException('Assignment lifecycle upgrade found overlapping legacy assignments: '.json_encode($overlaps, JSON_THROW_ON_ERROR));
        }
        DB::unprepared(<<<'SQL'
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;
            ALTER TABLE iomdms.supervisor_zone_assignments
                ALTER COLUMN effective_to SET NOT NULL,
                ADD COLUMN description TEXT,
                ADD COLUMN cancelled_at TIMESTAMPTZ,
                ADD COLUMN cancelled_by UUID,
                ADD COLUMN cancellation_reason TEXT,
                ADD COLUMN renewed_from_assignment_id UUID,
                DROP CONSTRAINT ck_supervisor_zone_assignments_status,
                ADD CONSTRAINT ck_supervisor_zone_assignments_status CHECK (status IN ('active', 'ended', 'cancelled')),
                ADD CONSTRAINT fk_supervisor_zone_assignments_cancelled_by FOREIGN KEY (cancelled_by) REFERENCES iomdms.managers(user_id) ON DELETE RESTRICT,
                ADD CONSTRAINT fk_supervisor_zone_assignments_renewal FOREIGN KEY (renewed_from_assignment_id) REFERENCES iomdms.supervisor_zone_assignments(assignment_id) ON DELETE RESTRICT,
                ADD CONSTRAINT ck_supervisor_zone_assignments_cancel CHECK (
                    (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL
                        AND cancellation_reason IS NOT NULL AND length(btrim(cancellation_reason)) >= 10
                        AND (cancelled_at AT TIME ZONE 'Asia/Colombo')::date BETWEEN effective_from AND effective_to)
                    OR (status <> 'cancelled' AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)),
                ADD CONSTRAINT ck_supervisor_zone_assignments_renewal CHECK (renewed_from_assignment_id IS NULL OR renewed_from_assignment_id <> assignment_id),
                ADD COLUMN occupancy_period DATERANGE GENERATED ALWAYS AS (
                    daterange(effective_from,
                        CASE WHEN status = 'cancelled' THEN (cancelled_at AT TIME ZONE 'Asia/Colombo')::date ELSE effective_to + 1 END, '[)')
                ) STORED;
            CREATE UNIQUE INDEX uq_supervisor_zone_assignments_renewal ON iomdms.supervisor_zone_assignments(renewed_from_assignment_id) WHERE renewed_from_assignment_id IS NOT NULL;
            CREATE INDEX ix_supervisor_zone_assignments_cancelled_by ON iomdms.supervisor_zone_assignments(cancelled_by) WHERE cancelled_by IS NOT NULL;
            CREATE INDEX ix_supervisor_zone_assignments_zone_dates ON iomdms.supervisor_zone_assignments(zone_id, effective_from, effective_to);
            CREATE INDEX ix_supervisor_zone_assignments_supervisor_dates ON iomdms.supervisor_zone_assignments(supervisor_id, effective_from, effective_to);
            ALTER TABLE iomdms.supervisor_zone_assignments
                ADD CONSTRAINT ex_supervisor_zone_assignments_supervisor EXCLUDE USING gist (supervisor_id WITH =, occupancy_period WITH &&),
                ADD CONSTRAINT ex_supervisor_zone_assignments_zone EXCLUDE USING gist (zone_id WITH =, occupancy_period WITH &&);
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Forward-only assignment history upgrade. Restore a reviewed backup instead of discarding renewal or cancellation evidence.');
    }
};
