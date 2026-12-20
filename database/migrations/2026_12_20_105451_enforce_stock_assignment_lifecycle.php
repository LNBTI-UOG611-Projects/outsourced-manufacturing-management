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
        DB::statement('LOCK TABLE iomdms.stocks IN ACCESS EXCLUSIVE MODE');
        if (DB::table('iomdms.stocks')->select('outside_worker_id', 'week_start_date')->where('status', '<>', 'cancelled')
            ->groupBy('outside_worker_id', 'week_start_date')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate non-cancelled Worker/week stocks require an explicit business resolution before upgrading. No records were changed.');
        }
        DB::statement('ALTER TABLE iomdms.stocks DROP CONSTRAINT ck_stocks_status');
        DB::statement("ALTER TABLE iomdms.stocks ADD CONSTRAINT ck_stocks_status CHECK (status IN ('planned', 'nets_assigned', 'in_progress', 'completed', 'cancelled'))");
        DB::statement('DROP INDEX iomdms.uq_stocks_worker_week_active');
        DB::statement("CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks(outside_worker_id, week_start_date) WHERE status <> 'cancelled'");
    }

    public function down(): void
    {
        throw new RuntimeException('Assigned stock lifecycle is forward-only; preserve stock and NET records.');
    }
};
