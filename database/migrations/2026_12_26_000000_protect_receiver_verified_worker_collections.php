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
        DB::statement('LOCK TABLE iomdms.stock_handovers, iomdms.stock_handover_items, iomdms.stock_items IN ACCESS EXCLUSIVE MODE');
        // Version 2 distinguishes independently confirmed collections from legacy receiver-recorded collections.
        DB::statement('ALTER TABLE iomdms.stock_handovers DROP CONSTRAINT ck_stock_handovers_protocol');
        DB::statement('ALTER TABLE iomdms.stock_handovers ADD CONSTRAINT ck_stock_handovers_protocol CHECK (protocol_version IN (0,1,2) AND (protocol_version <> 2 OR type = \'worker_to_driver\'))');
        DB::statement(<<<'SQL'
            ALTER TABLE iomdms.stock_handovers ADD CONSTRAINT ck_worker_collection_receiver CHECK (
                protocol_version <> 2 OR (
                    from_user_id <> to_user_id AND route_stop_visit_id IS NOT NULL AND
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
                foreach (["('company_to_driver', 'driver_to_worker')", "('company_to_driver','driver_to_worker')"] as $types) {
                    $old = "$alias.protocol_version = 1 AND $alias.type IN $types";
                    $definition = str_replace($old, "(($old) OR ($alias.protocol_version = 2 AND $alias.type = 'worker_to_driver'))", $definition, $count);
                    $changed += $count;
                }
            }
            if ($changed === 0) {
                throw new RuntimeException("Unexpected {$function} definition; migration stopped without weakening existing guards.");
            }
            // PostgreSQL supplies this definition; it is deliberately dynamic DDL.
            if (DB::connection()->getPdo()->exec($definition) === false) {
                throw new RuntimeException("Could not protect {$function}; migration stopped.");
            }
        }
        $definition = DB::scalar("SELECT pg_get_functiondef('iomdms.guard_net_terminal_status()'::regprocedure)");
        if (! is_string($definition)) {
            throw new RuntimeException('Missing manufacturing terminal guard; migration stopped.');
        }
        $old = "RAISE EXCEPTION 'Partial finalization is reserved for the future collection workflow';";
        $new = <<<'SQL'
            IF OLD.status NOT IN ('planned','in_progress') OR NEW.progress_percent IS DISTINCT FROM OLD.progress_percent
               OR NOT EXISTS (
                    SELECT 1 FROM iomdms.stock_handovers h
                    JOIN iomdms.stock_handover_items l ON l.handover_id = h.handover_id
                    WHERE h.stock_id = NEW.stock_id AND l.stock_item_id = NEW.item_id
                      AND h.type = 'worker_to_driver' AND h.protocol_version = 2 AND h.status IN ('completed','partial')
                      AND h.receiver_confirmed_by = h.to_user_id AND l.verified_by = h.to_user_id
                      AND l.verification_required AND l.outcome = 'transferred' AND NOT l.missing
                      AND l.verified_at = h.receiver_confirmed_at
                ) THEN RAISE EXCEPTION 'Partial finalization requires independently confirmed collection preserving actual progress'; END IF;
            SQL;
        $definition = str_replace($old, $new, $definition, $count);
        if ($count !== 1) {
            throw new RuntimeException('Unexpected manufacturing terminal guard; no changes applied.');
        }
        if (DB::connection()->getPdo()->exec($definition) === false) {
            throw new RuntimeException('Could not protect manufacturing terminal status; migration stopped.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Collection verification history is forward-only.');
    }
};
