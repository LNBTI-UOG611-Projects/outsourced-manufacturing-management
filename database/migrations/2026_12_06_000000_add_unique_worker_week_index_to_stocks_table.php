<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE iomdms.stocks IN SHARE ROW EXCLUSIVE MODE');

        $duplicates = DB::table('iomdms.stocks')
            ->selectRaw('outside_worker_id, week_start_date, count(*) AS duplicate_count')
            ->where('status', '<>', 'cancelled')
            ->groupBy('outside_worker_id', 'week_start_date')
            ->havingRaw('count(*) > 1')
            ->orderBy('outside_worker_id')->orderBy('week_start_date')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot create uq_stocks_worker_week_active. Review these duplicate non-cancelled worker/week groups: '
                .json_encode($duplicates->all(), JSON_THROW_ON_ERROR)
            );
        }

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS uq_stocks_worker_week_active
            ON iomdms.stocks (outside_worker_id, week_start_date)
            WHERE status <> 'cancelled'
            SQL);

        $matches = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM pg_index
                WHERE indexrelid = 'iomdms.uq_stocks_worker_week_active'::regclass
                    AND indrelid = 'iomdms.stocks'::regclass
                    AND indisunique AND indisvalid AND indisready AND indislive
                    AND pg_get_indexdef(indexrelid) =
                        'CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks USING btree (outside_worker_id, week_start_date) WHERE ((status)::text <> ''cancelled''::text)'
            )
            SQL);

        if (! $matches) {
            throw new RuntimeException('The existing iomdms.uq_stocks_worker_week_active does not match the required partial unique index.');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS iomdms.uq_stocks_worker_week_active');
    }
};
