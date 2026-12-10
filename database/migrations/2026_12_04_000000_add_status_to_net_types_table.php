<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE iomdms.net_types ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'active'");

        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint
                    WHERE conrelid = 'iomdms.net_types'::regclass
                      AND conname = 'ck_net_types_status'
                ) THEN
                    ALTER TABLE iomdms.net_types
                        ADD CONSTRAINT ck_net_types_status
                        CHECK (status IN ('active', 'inactive', 'discontinued'));
                END IF;
            END
            $$;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only because rollback would erase net type lifecycle data.');
    }
};
