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
        DB::statement('ALTER TABLE iomdms.stocks ADD COLUMN net_type_id UUID, ADD CONSTRAINT fk_stocks_planned_net_type FOREIGN KEY (net_type_id) REFERENCES iomdms.net_types(net_type_id) ON DELETE RESTRICT');
        DB::statement('CREATE INDEX idx_stocks_net_type ON iomdms.stocks(net_type_id)');
        DB::statement('DROP INDEX iomdms.uq_stocks_worker_week_active');
        DB::statement("CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks(outside_worker_id,week_start_date) WHERE status <> 'cancelled' AND net_type_id IS NULL");
    }

    public function down(): void
    {
        throw new RuntimeException('Delivery stock planning is forward-only; preserve planned Net Types and restore a reviewed backup if necessary.');
    }
};
