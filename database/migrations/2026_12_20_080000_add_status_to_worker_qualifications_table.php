<?php

use App\Actions\IomdmsDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        IomdmsDatabase::assertIdentityMigrationTarget(DB::connection());
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        Schema::table('iomdms.worker_qualifications', function (Blueprint $table): void {
            $table->string('status', 20)->default('qualified');
        });
        DB::statement("ALTER TABLE iomdms.worker_qualifications ADD CONSTRAINT ck_worker_qualifications_status CHECK (status IN ('qualified', 'disqualified'))");
    }

    public function down(): void
    {
        throw new RuntimeException('Qualification status history is forward-only; restore a reviewed backup instead.');
    }
};
