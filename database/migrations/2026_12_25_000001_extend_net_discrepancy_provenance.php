<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE iomdms.stock_items, iomdms.stock_item_discrepancies IN ACCESS EXCLUSIVE MODE;
            ALTER TABLE iomdms.stock_item_discrepancies
                DROP CONSTRAINT fk_item_discrepancies_reporter,
                ADD CONSTRAINT fk_item_discrepancies_reporter FOREIGN KEY (reported_by) REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
                ADD COLUMN originating_handover_id UUID,
                ADD COLUMN report_source VARCHAR(30) NOT NULL DEFAULT 'legacy_manual',
                ADD COLUMN recorded_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ADD COLUMN resolution_outcome VARCHAR(30),
                ADD CONSTRAINT fk_discrepancy_handover_item FOREIGN KEY (originating_handover_id, stock_item_id)
                    REFERENCES iomdms.stock_handover_items(handover_id, stock_item_id) ON DELETE RESTRICT,
                ADD CONSTRAINT ck_discrepancy_source CHECK (
                    (report_source IN ('receiver_confirmation', 'legacy_reconciliation') AND category = 'missing_item' AND originating_handover_id IS NOT NULL)
                    OR (report_source IN ('legacy_manual', 'supervisor_report', 'worker_report') AND originating_handover_id IS NULL)
                ),
                ADD CONSTRAINT ck_discrepancy_outcome CHECK (
                    (status = 'open' AND resolution_outcome IS NULL)
                    OR (status = 'resolved' AND (
                        (resolution_outcome IS NULL AND report_source = 'legacy_manual')
                        OR (resolution_outcome IS NOT NULL AND resolution_outcome IN ('resolved_without_change', 'usable', 'cancelled', 'not_manufactured'))
                    ))
                ),
                ADD CONSTRAINT ck_discrepancy_outcome_category CHECK (
                    resolution_outcome IS NULL OR resolution_outcome IN ('resolved_without_change', 'cancelled')
                    OR (category = 'manufacturing_defect' AND resolution_outcome IN ('usable', 'not_manufactured'))
                );
            CREATE UNIQUE INDEX uq_discrepancy_missing_handover_item ON iomdms.stock_item_discrepancies(originating_handover_id, stock_item_id)
                WHERE category = 'missing_item' AND originating_handover_id IS NOT NULL;

            CREATE FUNCTION iomdms.guard_net_discrepancy_history() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Discrepancy history cannot be deleted'; END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status = 'resolved' OR (to_jsonb(NEW) - ARRAY['status','resolved_by','resolution_note','resolved_at','resolution_outcome'])
                        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','resolved_by','resolution_note','resolved_at','resolution_outcome']) THEN
                        RAISE EXCEPTION 'Discrepancy history is immutable except for its initial resolution';
                    END IF;
                END IF;
                IF NEW.originating_handover_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM iomdms.stock_handovers h JOIN iomdms.stock_handover_items line USING(handover_id)
                    WHERE h.handover_id = NEW.originating_handover_id AND line.stock_item_id = NEW.stock_item_id
                      AND h.protocol_version = 1 AND h.type IN ('company_to_driver','driver_to_worker')
                      AND h.status IN ('partial','failed') AND h.receiver_confirmed_by = NEW.reported_by
                      AND h.to_user_id = NEW.reported_by AND h.receiver_confirmed_at = NEW.reported_at
                      AND line.outcome = 'not_transferred' AND line.missing AND line.verified_by = NEW.reported_by
                      AND line.verified_at = h.receiver_confirmed_at
                ) THEN RAISE EXCEPTION 'Missing NET report requires exact finalized receiver evidence'; END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER trg_net_discrepancy_history BEFORE INSERT OR UPDATE OR DELETE ON iomdms.stock_item_discrepancies
                FOR EACH ROW EXECUTE FUNCTION iomdms.guard_net_discrepancy_history();

            CREATE FUNCTION iomdms.guard_net_terminal_status() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NEW.status IN ('cancelled','not_manufactured') AND NOT EXISTS (
                        SELECT 1 FROM iomdms.stock_item_discrepancies d WHERE d.stock_item_id = NEW.item_id AND d.status = 'resolved'
                          AND d.resolution_outcome = NEW.status
                          AND (NEW.status <> 'not_manufactured' OR d.category = 'manufacturing_defect')
                    ) THEN RAISE EXCEPTION 'Terminal NET status requires a resolved inspected discrepancy'; END IF;
                    IF NEW.status = 'partially_completed' THEN
                        RAISE EXCEPTION 'Partial finalization is reserved for the future collection workflow';
                    END IF;
                    IF OLD.status IN ('cancelled','not_manufactured','partially_completed','verified') THEN
                        RAISE EXCEPTION 'Finalized NET manufacturing status cannot be reopened';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER trg_net_terminal_status BEFORE UPDATE OF status ON iomdms.stock_items
                FOR EACH ROW EXECUTE FUNCTION iomdms.guard_net_terminal_status();
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Discrepancy provenance and inspection history are forward-only.');
    }
};
