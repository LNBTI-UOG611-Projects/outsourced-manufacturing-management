<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE iomdms.stock_item_sections (
                stock_item_id UUID PRIMARY KEY REFERENCES iomdms.stock_items(item_id) ON DELETE RESTRICT,
                top_percent SMALLINT NOT NULL CHECK (top_percent BETWEEN 0 AND 100),
                left_percent SMALLINT NOT NULL CHECK (left_percent BETWEEN 0 AND 100),
                back_percent SMALLINT NOT NULL CHECK (back_percent BETWEEN 0 AND 100),
                right_percent SMALLINT NOT NULL CHECK (right_percent BETWEEN 0 AND 100),
                bottom_percent SMALLINT NOT NULL CHECK (bottom_percent BETWEEN 0 AND 100),
                revision BIGINT NOT NULL CHECK (revision > 0),
                last_submission_id UUID NOT NULL UNIQUE,
                updated_by UUID NOT NULL REFERENCES iomdms.outside_workers(user_id) ON DELETE RESTRICT,
                updated_at TIMESTAMPTZ NOT NULL
            );

            CREATE FUNCTION iomdms.guard_stock_item_sections() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE parent_status TEXT; current_progress INTEGER; owner UUID;
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Manufacturing section history cannot be deleted'; END IF;
                SELECT i.status, i.progress_percent, s.outside_worker_id INTO parent_status, current_progress, owner
                    FROM iomdms.stock_items i JOIN iomdms.stocks s USING(stock_id) WHERE i.item_id = NEW.stock_item_id;
                IF NEW.updated_by IS DISTINCT FROM owner THEN RAISE EXCEPTION 'Section actor must own the NET stock'; END IF;
                IF parent_status NOT IN ('planned','in_progress') THEN RAISE EXCEPTION 'Finalized manufacturing sections are read-only'; END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.revision <> 1 THEN RAISE EXCEPTION 'Section revisions start at one'; END IF;
                    IF current_progress > 0 AND NEW.top_percent + NEW.left_percent + NEW.back_percent + NEW.right_percent + NEW.bottom_percent <> 500 THEN
                        RAISE EXCEPTION 'Legacy section breakdown is unknown; only explicit full completion may initialize it';
                    END IF;
                ELSE
                    IF NEW.stock_item_id <> OLD.stock_item_id OR NEW.revision <> OLD.revision + 1
                        OR NEW.updated_at < OLD.updated_at OR NEW.last_submission_id = OLD.last_submission_id
                        OR NEW.top_percent < OLD.top_percent OR NEW.left_percent < OLD.left_percent
                        OR NEW.back_percent < OLD.back_percent OR NEW.right_percent < OLD.right_percent OR NEW.bottom_percent < OLD.bottom_percent THEN
                        RAISE EXCEPTION 'Section revisions must advance without decreasing recorded progress';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER trg_guard_stock_item_sections BEFORE INSERT OR UPDATE OR DELETE ON iomdms.stock_item_sections
                FOR EACH ROW EXECUTE FUNCTION iomdms.guard_stock_item_sections();

            CREATE FUNCTION iomdms.check_stock_item_section_aggregate() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE item UUID; section_sum INTEGER; overall INTEGER; saved INTEGER; state TEXT;
            BEGIN
                IF TG_TABLE_NAME = 'stock_items' THEN item := NEW.item_id; ELSE item := NEW.stock_item_id; END IF;
                SELECT top_percent + left_percent + back_percent + right_percent + bottom_percent INTO section_sum
                    FROM iomdms.stock_item_sections WHERE stock_item_id = item;
                IF section_sum IS NULL THEN RETURN NULL; END IF;
                overall := CASE WHEN section_sum = 500 THEN 100 ELSE LEAST(99, (section_sum + 2) / 5) END;
                SELECT progress_percent, status INTO saved, state FROM iomdms.stock_items WHERE item_id = item;
                IF saved IS DISTINCT FROM overall OR (section_sum = 500 AND state NOT IN ('completed','verified','cancelled'))
                    OR (section_sum < 500 AND state IN ('completed','verified')) THEN
                    RAISE EXCEPTION 'NET aggregate must match its five saved section percentages';
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER ct_stock_item_sections_aggregate AFTER INSERT OR UPDATE ON iomdms.stock_item_sections
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION iomdms.check_stock_item_section_aggregate();
            CREATE CONSTRAINT TRIGGER ct_stock_item_progress_aggregate AFTER UPDATE ON iomdms.stock_items
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION iomdms.check_stock_item_section_aggregate();
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Saved manufacturing section history is forward-only.');
    }
};
