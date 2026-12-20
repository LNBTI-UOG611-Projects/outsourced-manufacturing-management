<?php

namespace App\Zones;

use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AssignmentPeriod
{
    public static function today(): string
    {
        return CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)->toDateString();
    }

    public static function query(string $from, string $to): Builder
    {
        return self::scope(DB::table('iomdms.supervisor_zone_assignments'), $from, $to);
    }

    public static function scope(Builder $query, string $from, string $to, string $alias = ''): Builder
    {
        $prefix = $alias === '' ? '' : $alias.'.';

        return $query->whereIn($prefix.'status', ['active', 'scheduled'])
            ->where($prefix.'effective_from', '<=', $to)
            ->where(fn (Builder $dates) => $dates->whereNull($prefix.'effective_to')->orWhere($prefix.'effective_to', '>=', $from));
    }

    public static function status(stdClass $assignment): string
    {
        // Terminal legacy records never silently regain authority, even if their dates are inconsistent.
        if (in_array($assignment->status, ['cancelled', 'ended'], true)) {
            return $assignment->status;
        }

        return self::statusForDates($assignment->effective_from, $assignment->effective_to);
    }

    public static function statusForDates(string $from, ?string $to): string
    {
        $today = self::today();

        return $to !== null && $to < $today ? 'ended' : ($from > $today ? 'scheduled' : 'active');
    }

    public static function effective(stdClass $assignment): bool
    {
        return self::status($assignment) === 'active' && $assignment->effective_from <= self::today() && $assignment->effective_to >= self::today();
    }
}
