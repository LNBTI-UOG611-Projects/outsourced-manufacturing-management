<?php

use App\Actions\IomdmsDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        IomdmsDatabase::assertIdentityMigrationTarget(DB::connection());
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        DB::statement('LOCK TABLE iomdms.routes, iomdms.route_assignments IN ACCESS EXCLUSIVE MODE');
        $rejected = DB::table('iomdms.routes')->where('status', 'rejected')->pluck('route_id');
        $assignments = DB::table('iomdms.route_assignments')->whereIn('route_id', $rejected)->get();
        foreach ($assignments as $assignment) {
            foreach (['route_stop_visits', 'stock_handovers', 'location_updates', 'driver_earnings'] as $table) {
                if (DB::table('iomdms.'.$table)->where('route_assignment_id', $assignment->assign_id)->exists()) {
                    throw new RuntimeException('A rejected route has operational history. Resolve its lifecycle explicitly before upgrading.');
                }
            }
            if (! in_array($assignment->status, ['scheduled', 'cancelled'], true)) {
                throw new RuntimeException('A rejected route has an active or completed journey. Review its history before upgrading.');
            }
            foreach (['started_at', 'finished_at', 'actual_dist_km', 'payable_dist_km', 'dist_confirmed_at', 'dist_confirmed_by'] as $field) {
                if ($assignment->$field !== null) {
                    throw new RuntimeException('A rejected route has protected journey data. Review its history before upgrading.');
                }
            }
        }
        DB::statement('ALTER TABLE iomdms.routes DROP CONSTRAINT ck_routes_status');
        DB::table('iomdms.route_assignments')->whereIn('route_id', $rejected)->where('status', 'scheduled')->update(['status' => 'cancelled']);
        DB::table('iomdms.routes')->where('status', 'rejected')->update(['status' => 'cancelled']);
        DB::statement("ALTER TABLE iomdms.routes ADD CONSTRAINT ck_routes_status CHECK (status IN ('proposed', 'approved', 'cancelled'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Route cancellation history is forward-only. Use a reviewed forward migration.');
    }
};
