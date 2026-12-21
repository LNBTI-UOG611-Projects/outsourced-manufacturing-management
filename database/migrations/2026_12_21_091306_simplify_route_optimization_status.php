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
        DB::statement('LOCK TABLE iomdms.routes IN ACCESS EXCLUSIVE MODE');
        DB::statement('ALTER TABLE iomdms.routes DROP CONSTRAINT ck_routes_optimization_status');
        /** Legacy processing flags do not prove the final saved stop sequence matched a recommendation. */
        DB::table('iomdms.routes')->update(['optimization_status' => 'not_optimized']);
        DB::statement("ALTER TABLE iomdms.routes ALTER COLUMN optimization_status SET DEFAULT 'not_optimized'");
        DB::statement('ALTER TABLE iomdms.routes ALTER COLUMN optimization_status SET NOT NULL');
        DB::statement("ALTER TABLE iomdms.routes ADD CONSTRAINT ck_routes_optimization_status CHECK (optimization_status IN ('optimized', 'not_optimized'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Final route optimization classification is forward-only; legacy processing flags cannot be reconstructed.');
    }
};
