<?php

namespace App\Distribution;

use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CollectionWindow
{
    public static function allows(Stock $stock, string $assignment, CarbonImmutable $now): bool
    {
        return in_array(self::state($stock->getKey(), $stock->week_start_date->toDateString(), $assignment, $now), ['due', 'overdue', 'early'], true);
    }

    public static function state(string $stock, string $week, string $assignment, CarbonImmutable $now): string
    {
        $today = $now->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString();
        $due = CarbonImmutable::parse($week, Stock::BUSINESS_TIMEZONE)->addWeek()->toDateString();
        $record = DB::table('iomdms.audit_logs')->where('entity_type', 'stock')->where('entity_id', $stock)
            ->where('action', 'stock_collection_window')->orderByDesc('timestamp')->orderByDesc('audit_id')->first();
        $exception = $record === null ? [] : json_decode($record->new_values, true, flags: JSON_THROW_ON_ERROR);
        if (($exception['kind'] ?? null) === 'extension' && $today <= ($exception['until'] ?? '')) {
            return 'extended';
        }
        if ($today >= $due) {
            return $today === $due ? 'due' : 'overdue';
        }

        return ($exception['kind'] ?? null) === 'early' && ($exception['assignment'] ?? null) === $assignment
            && ($exception['until'] ?? null) === $today ? 'early' : 'upcoming';
    }
}
