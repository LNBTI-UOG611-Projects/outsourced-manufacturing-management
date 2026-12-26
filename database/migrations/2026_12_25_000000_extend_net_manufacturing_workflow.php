<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE iomdms.stock_items IN ACCESS EXCLUSIVE MODE');
        if (DB::table('iomdms.stock_items')->whereNotNull('monthly_earning_id')->where('status', '<>', 'verified')->exists()) {
            throw new RuntimeException('Unverified NETs already linked to earnings require manual review; no records were changed.');
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE iomdms.stock_items DROP CONSTRAINT ck_stock_items_workflow;
            ALTER TABLE iomdms.stock_items ADD CONSTRAINT ck_stock_items_workflow CHECK (
                (status = 'planned' AND progress_percent = 0 AND completed_at IS NULL AND verified_at IS NULL AND verified_by IS NULL)
                OR (status IN ('in_progress', 'partially_completed', 'not_manufactured') AND progress_percent BETWEEN 0 AND 99 AND completed_at IS NULL AND verified_at IS NULL AND verified_by IS NULL)
                OR (status = 'completed' AND progress_percent = 100 AND completed_at IS NOT NULL AND verified_at IS NULL AND verified_by IS NULL)
                OR (status = 'cancelled' AND verified_at IS NULL AND verified_by IS NULL AND ((progress_percent < 100 AND completed_at IS NULL) OR (progress_percent = 100 AND completed_at IS NOT NULL)))
                OR (status = 'verified' AND progress_percent = 100 AND completed_at IS NOT NULL AND verified_at IS NOT NULL AND verified_by IS NOT NULL AND verified_at >= completed_at)
            );
            ALTER TABLE iomdms.stock_items ADD CONSTRAINT ck_stock_items_payable CHECK (monthly_earning_id IS NULL OR status = 'verified');
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('NET manufacturing history is forward-only.');
    }
};
