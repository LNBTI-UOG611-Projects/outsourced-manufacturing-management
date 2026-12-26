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
        DB::statement('LOCK TABLE iomdms.stock_handovers, iomdms.stock_handover_items IN ACCESS EXCLUSIVE MODE');
        DB::statement('ALTER TABLE iomdms.stock_handovers DROP CONSTRAINT ck_stock_handovers_protocol');
        DB::statement("ALTER TABLE iomdms.stock_handovers ADD CONSTRAINT ck_stock_handovers_protocol CHECK (protocol_version IN (0,1,2,3) AND (protocol_version <> 2 OR type = 'worker_to_driver') AND (protocol_version <> 3 OR type = 'driver_to_company'))");
        DB::statement(<<<'SQL'
            ALTER TABLE iomdms.stock_handovers ADD CONSTRAINT ck_company_return_receiver CHECK (
                protocol_version <> 3 OR (
                    from_user_id <> to_user_id AND route_stop_visit_id IS NULL AND
                    ((status = 'pending' AND receiver_confirmed_by IS NULL AND receiver_confirmed_at IS NULL AND handover_date = offered_at)
                    OR (status IN ('completed','partial','failed') AND receiver_confirmed_by IS NOT NULL
                        AND receiver_confirmed_by = to_user_id AND receiver_confirmed_at IS NOT NULL
                        AND receiver_confirmed_at >= offered_at AND handover_date = receiver_confirmed_at))))
            SQL);
        foreach (['guard_receiver_handover', 'guard_receiver_handover_item', 'guard_net_discrepancy_history'] as $function) {
            $definition = DB::scalar("SELECT pg_get_functiondef(('iomdms.{$function}()')::regprocedure)");
            if (! is_string($definition)) {
                throw new RuntimeException("Missing {$function} definition; migration stopped.");
            }
            $changed = 0;
            foreach (['NEW', 'OLD', 'parent', 'h'] as $alias) {
                $old = "$alias.protocol_version = 2 AND $alias.type = 'worker_to_driver'";
                $definition = str_replace($old, "(($old) OR ($alias.protocol_version = 3 AND $alias.type = 'driver_to_company'))", $definition, $count);
                $changed += $count;
            }
            if ($changed === 0) {
                throw new RuntimeException("Unexpected {$function} definition; Company return protections were not applied.");
            }
            // PostgreSQL supplies this definition; it is deliberately dynamic DDL.
            if (DB::connection()->getPdo()->exec($definition) === false) {
                throw new RuntimeException("Could not protect {$function}; migration stopped.");
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Company receipt history is forward-only.');
    }
};
