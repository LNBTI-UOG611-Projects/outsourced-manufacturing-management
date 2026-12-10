<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE iomdms.stock_items IN SHARE ROW EXCLUSIVE MODE');

        // Reserve numeric legacy variants, including lowercase prefixes and nonstandard padding.
        $highest = DB::scalar(<<<'SQL'
            SELECT coalesce(max(substring(unique_net_no FROM 5)::numeric), 0)::text
            FROM iomdms.stock_items
            WHERE unique_net_no ~* '^NET-[0-9]+$'
            SQL);

        if (DB::scalar('SELECT ?::numeric >= 9223372036854775807', [$highest])) {
            throw new RuntimeException('An existing numeric NET identifier leaves no safe BIGINT starting value. Review the identifier namespace.');
        }

        if (DB::scalar("SELECT to_regclass('iomdms.stock_item_net_no_seq') IS NULL")) {
            $start = DB::scalar('SELECT (?::bigint + 1)::text', [$highest]);
            DB::statement("CREATE SEQUENCE iomdms.stock_item_net_no_seq AS BIGINT INCREMENT BY 1 MINVALUE 1 START WITH {$start} NO CYCLE CACHE 1");

            return;
        }

        $compatible = DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_sequence
                WHERE seqrelid = 'iomdms.stock_item_net_no_seq'::regclass
                    AND seqtypid = 'bigint'::regtype
                    AND seqincrement = 1 AND seqmin = 1 AND seqmax = 9223372036854775807
                    AND seqcache = 1 AND NOT seqcycle
                    AND NOT EXISTS (
                        SELECT 1 FROM pg_depend
                        WHERE objid = seqrelid AND classid = 'pg_class'::regclass
                            AND deptype IN ('a', 'i')
                    )
            )
            SQL);

        if (! $compatible) {
            throw new RuntimeException('The existing StockItem number sequence has an incompatible definition.');
        }

        $safe = DB::scalar(<<<'SQL'
            SELECT last_value::numeric + CASE WHEN is_called THEN 1 ELSE 0 END > ?::numeric
                AND (NOT is_called OR last_value < 9223372036854775807)
            FROM iomdms.stock_item_net_no_seq
            SQL, [$highest]);

        if (! $safe) {
            throw new RuntimeException('The existing StockItem number sequence is behind issued identifiers or exhausted. It was left unchanged.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('StockItem numbering is forward-only. Keep the sequence to preserve issued numbers.');
    }
};
