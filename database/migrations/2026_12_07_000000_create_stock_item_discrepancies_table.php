<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE iomdms.stock_items IN SHARE UPDATE EXCLUSIVE MODE');

        if (DB::scalar("SELECT to_regclass('iomdms.stock_item_discrepancies') IS NULL")) {
            DB::unprepared(<<<'SQL'
                CREATE TABLE iomdms.stock_item_discrepancies (
                    discrepancy_id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                    stock_item_id UUID NOT NULL,
                    reported_by UUID NOT NULL,
                    category VARCHAR(40) NOT NULL,
                    description VARCHAR(2000) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'open',
                    reported_at TIMESTAMPTZ NOT NULL,
                    resolved_by UUID,
                    resolution_note VARCHAR(2000),
                    resolved_at TIMESTAMPTZ,

                    CONSTRAINT fk_item_discrepancies_item
                        FOREIGN KEY (stock_item_id) REFERENCES iomdms.stock_items (item_id) ON DELETE RESTRICT,
                    CONSTRAINT fk_item_discrepancies_reporter
                        FOREIGN KEY (reported_by) REFERENCES iomdms.supervisors (user_id) ON DELETE RESTRICT,
                    CONSTRAINT fk_item_discrepancies_resolver
                        FOREIGN KEY (resolved_by) REFERENCES iomdms.supervisors (user_id) ON DELETE RESTRICT,
                    CONSTRAINT ck_item_discrepancies_category CHECK (
                        category IN ('missing_item', 'manufacturing_defect', 'incorrect_item', 'handover_inconsistency', 'other')
                    ),
                    CONSTRAINT ck_item_discrepancies_description CHECK (description ~ '[^[:space:]]'),
                    CONSTRAINT ck_item_discrepancies_resolution CHECK (
                        (status = 'open' AND resolved_by IS NULL AND resolution_note IS NULL AND resolved_at IS NULL)
                        OR (status = 'resolved' AND resolved_by IS NOT NULL AND resolution_note IS NOT NULL
                            AND resolution_note ~ '[^[:space:]]' AND resolved_at IS NOT NULL AND resolved_at >= reported_at)
                    )
                );

                CREATE INDEX idx_item_discrepancies_history ON iomdms.stock_item_discrepancies (stock_item_id, reported_at DESC);
                CREATE INDEX idx_item_discrepancies_open ON iomdms.stock_item_discrepancies (stock_item_id) WHERE status = 'open';
                SQL);

            return;
        }

        // Fresh installs already have the table from the confirmed SQL.
        $constraints = DB::scalar(<<<'SQL'
            SELECT count(*) FROM pg_constraint
            WHERE conrelid = 'iomdms.stock_item_discrepancies'::regclass AND convalidated
              AND conname IN ('stock_item_discrepancies_pkey', 'fk_item_discrepancies_item',
                'fk_item_discrepancies_reporter', 'fk_item_discrepancies_resolver',
                'ck_item_discrepancies_category', 'ck_item_discrepancies_description', 'ck_item_discrepancies_resolution')
            SQL);
        $indexes = DB::scalar(<<<'SQL'
            SELECT count(*) FROM pg_index
            WHERE indrelid = 'iomdms.stock_item_discrepancies'::regclass AND indisvalid
              AND indexrelid IN (to_regclass('iomdms.idx_item_discrepancies_history'), to_regclass('iomdms.idx_item_discrepancies_open'))
            SQL);

        if ((int) $constraints !== 7 || (int) $indexes !== 2) {
            throw new RuntimeException('The existing StockItem discrepancy table does not match the confirmed schema.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('StockItem discrepancy history is forward-only.');
    }
};
