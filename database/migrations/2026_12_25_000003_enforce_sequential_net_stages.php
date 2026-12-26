<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('LOCK TABLE iomdms.stock_item_sections IN SHARE ROW EXCLUSIVE MODE');
        $valid = 'top_percent IN (0,100) AND left_percent IN (0,100) AND back_percent IN (0,100) AND right_percent IN (0,100) AND bottom_percent IN (0,100) AND top_percent >= left_percent AND left_percent >= back_percent AND back_percent >= right_percent AND right_percent >= bottom_percent';
        $invalid = DB::table('iomdms.stock_item_sections')->whereRaw('NOT ('.$valid.')')->pluck('stock_item_id');
        if ($invalid->isNotEmpty()) {
            throw new RuntimeException('Existing non-sequential or fractional manufacturing progress requires review; no records were converted. Affected NET IDs: '.$invalid->implode(', '));
        }
        DB::statement('ALTER TABLE iomdms.stock_item_sections ADD CONSTRAINT ck_stock_item_sections_sequential CHECK ('.$valid.')');
    }

    public function down(): void
    {
        throw new RuntimeException('Sequential manufacturing integrity is forward-only.');
    }
};
