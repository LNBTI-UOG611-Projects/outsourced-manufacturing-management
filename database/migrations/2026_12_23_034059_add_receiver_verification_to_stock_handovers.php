<?php

use App\Actions\IomdmsDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        IomdmsDatabase::assertIdentityMigrationTarget(DB::connection());
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        DB::unprepared(<<<'SQL'
            LOCK TABLE iomdms.stock_handovers, iomdms.stock_handover_items IN ACCESS EXCLUSIVE MODE;
            ALTER TABLE iomdms.stock_handovers
                ADD COLUMN protocol_version SMALLINT NOT NULL DEFAULT 0,
                ADD COLUMN offered_at TIMESTAMPTZ,
                ADD COLUMN receiver_confirmed_by UUID REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
                ADD COLUMN receiver_confirmed_at TIMESTAMPTZ;
            UPDATE iomdms.stock_handovers SET offered_at = handover_date;
            ALTER TABLE iomdms.stock_handovers
                ALTER COLUMN offered_at SET NOT NULL,
                ALTER COLUMN offered_at SET DEFAULT now(),
                ALTER COLUMN protocol_version SET DEFAULT 1,
                DROP CONSTRAINT ck_stock_handovers_status,
                ADD CONSTRAINT ck_stock_handovers_status CHECK (status IN ('pending', 'completed', 'partial', 'failed')),
                ADD CONSTRAINT ck_stock_handovers_protocol CHECK (protocol_version IN (0, 1)),
                ADD CONSTRAINT ck_stock_handovers_receiver CHECK (
                    protocol_version = 0 OR type NOT IN ('company_to_driver', 'driver_to_worker') OR
                    (status = 'pending' AND receiver_confirmed_by IS NULL AND receiver_confirmed_at IS NULL AND handover_date = offered_at) OR
                    (status IN ('completed', 'partial', 'failed') AND receiver_confirmed_by = to_user_id
                        AND receiver_confirmed_by IS NOT NULL AND receiver_confirmed_at IS NOT NULL
                        AND receiver_confirmed_at >= offered_at AND handover_date = receiver_confirmed_at));
            ALTER TABLE iomdms.stock_handover_items
                ADD COLUMN verification_required BOOLEAN NOT NULL DEFAULT false,
                ADD COLUMN verified_by UUID REFERENCES iomdms.system_users(user_id) ON DELETE RESTRICT,
                ADD COLUMN verified_at TIMESTAMPTZ,
                ADD COLUMN missing BOOLEAN NOT NULL DEFAULT false,
                DROP CONSTRAINT ck_stock_handover_items_outcome,
                ADD CONSTRAINT ck_stock_handover_items_outcome CHECK (outcome IN ('pending', 'transferred', 'not_transferred')),
                ADD CONSTRAINT ck_stock_handover_items_verification CHECK (NOT verification_required OR
                    (outcome = 'pending' AND verified_by IS NULL AND verified_at IS NULL AND NOT missing) OR
                    (outcome = 'transferred' AND verified_by IS NOT NULL AND verified_at IS NOT NULL AND NOT missing) OR
                    (outcome = 'not_transferred' AND verified_by IS NOT NULL AND verified_at IS NOT NULL AND missing));
            CREATE UNIQUE INDEX uq_pending_net_receipt ON iomdms.stock_handover_items(stock_item_id)
                WHERE verification_required AND outcome = 'pending';
            CREATE INDEX idx_handover_pending_receiver ON iomdms.stock_handovers(to_user_id, offered_at)
                WHERE status = 'pending';

            CREATE FUNCTION iomdms.guard_receiver_handover() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE offered_count BIGINT; received_count BIGINT;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.protocol_version = 1 AND NEW.type IN ('company_to_driver', 'driver_to_worker') AND NEW.status <> 'pending' THEN
                        RAISE EXCEPTION 'New issuance requires independent receiver verification' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.protocol_version = 1 AND OLD.type IN ('company_to_driver', 'driver_to_worker') THEN
                    IF TG_OP = 'DELETE' OR OLD.status <> 'pending' THEN
                        RAISE EXCEPTION 'Receiver handover history is immutable' USING ERRCODE = '23514';
                    END IF;
                    IF (to_jsonb(NEW) - ARRAY['status','handover_date','receiver_confirmed_by','receiver_confirmed_at'])
                        IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','handover_date','receiver_confirmed_by','receiver_confirmed_at']) THEN
                        RAISE EXCEPTION 'Offered identities and NET context are immutable' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.status <> 'pending' THEN
                        SELECT count(*), count(*) FILTER (WHERE outcome = 'transferred') INTO offered_count, received_count
                            FROM iomdms.stock_handover_items WHERE handover_id = OLD.handover_id;
                        IF offered_count = 0 OR EXISTS (SELECT 1 FROM iomdms.stock_handover_items
                            WHERE handover_id = OLD.handover_id AND (NOT verification_required OR outcome = 'pending'
                                OR verified_by IS DISTINCT FROM NEW.receiver_confirmed_by OR verified_at IS DISTINCT FROM NEW.receiver_confirmed_at))
                            OR NEW.status <> (CASE WHEN received_count = offered_count THEN 'completed' WHEN received_count = 0 THEN 'failed' ELSE 'partial' END) THEN
                            RAISE EXCEPTION 'Every offered NET requires a matching receiver result' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER guard_receiver_handover BEFORE INSERT OR UPDATE OR DELETE ON iomdms.stock_handovers
                FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover();

            CREATE FUNCTION iomdms.guard_receiver_handover_item() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE parent iomdms.stock_handovers%ROWTYPE; line_id UUID;
            BEGIN
                IF TG_OP = 'DELETE' THEN line_id := OLD.handover_id; ELSE line_id := NEW.handover_id; END IF;
                SELECT * INTO parent FROM iomdms.stock_handovers WHERE handover_id = line_id;
                IF parent.protocol_version = 1 AND parent.type IN ('company_to_driver', 'driver_to_worker') THEN
                    IF TG_OP = 'DELETE' OR parent.status <> 'pending' THEN
                        RAISE EXCEPTION 'Offered NET history is immutable' USING ERRCODE = '23514';
                    END IF;
                    IF NOT NEW.verification_required OR NOT EXISTS (SELECT 1 FROM iomdms.stock_items
                        WHERE item_id = NEW.stock_item_id AND stock_id = parent.stock_id) THEN
                        RAISE EXCEPTION 'Receiver verification and matching stock are required' USING ERRCODE = '23514';
                    END IF;
                    IF TG_OP = 'INSERT' AND NEW.outcome <> 'pending' THEN
                        RAISE EXCEPTION 'NETs must first be offered without transferring custody' USING ERRCODE = '23514';
                    END IF;
                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.outcome <> 'pending' OR (to_jsonb(NEW) - ARRAY['outcome','verified_by','verified_at','missing'])
                            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['outcome','verified_by','verified_at','missing'])
                            OR NEW.verified_by IS DISTINCT FROM parent.to_user_id OR NEW.verified_at < parent.offered_at THEN
                            RAISE EXCEPTION 'Only one immutable receiver result is permitted' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER guard_receiver_handover_item BEFORE INSERT OR UPDATE OR DELETE ON iomdms.stock_handover_items
                FOR EACH ROW EXECUTE FUNCTION iomdms.guard_receiver_handover_item();
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Receiver verification history is forward-only. Use a reviewed forward migration.');
    }
};
