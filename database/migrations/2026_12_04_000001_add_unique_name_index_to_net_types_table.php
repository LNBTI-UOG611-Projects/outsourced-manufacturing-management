<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Hold writers until the duplicate check and index creation have both finished.
        DB::statement('LOCK TABLE iomdms.net_types IN SHARE ROW EXCLUSIVE MODE');

        $duplicates = DB::table('iomdms.net_types')
            ->selectRaw('lower(type_name) AS normalized_name, count(*) AS duplicate_count')
            ->groupByRaw('lower(type_name)')
            ->havingRaw('count(*) > 1')
            ->orderBy('normalized_name')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot create uq_net_types_name_ci. Resolve these case-insensitive duplicate Net Type names before rerunning: '
                .json_encode($duplicates->all(), JSON_THROW_ON_ERROR)
            );
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS uq_net_types_name_ci ON iomdms.net_types (lower(type_name))');

        $matches = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM pg_index
                WHERE indexrelid = 'iomdms.uq_net_types_name_ci'::regclass
                    AND indrelid = 'iomdms.net_types'::regclass
                    AND indisunique AND indisvalid AND indisready
                    AND indpred IS NULL AND indnatts = 1
                    AND pg_get_expr(indexprs, indrelid) = 'lower((type_name)::text)'
            )
            SQL);

        if (! $matches) {
            throw new RuntimeException('The existing iomdms.uq_net_types_name_ci does not match the required unique expression index.');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS iomdms.uq_net_types_name_ci');
    }
};
