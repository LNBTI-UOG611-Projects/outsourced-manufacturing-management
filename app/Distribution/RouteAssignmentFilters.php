<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Manufacturing\DeliveryStockPlanning;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RouteAssignmentFilters
{
    public function __construct(private readonly DeliveryStockPlanning $weeks) {}

    /** @param list<string> $dates
     * @return array{filters: array{search: string, status: string, optimization: string, week: string, week_start: string}, weeks: array{current: ?array{start: string, end: string}, upcoming: ?array{start: string, end: string}, previous: list<array{start: string, end: string}>}, viewingPeriod: ?array{start: string, end: string}}
     */
    public function resolve(Request $request, ?int $deliveryDay, array $dates): array
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:180'],
            'status' => ['nullable', Rule::in(['proposed', 'approved', 'cancelled'])],
            'optimization' => ['nullable', Rule::in(['optimized', 'not_optimized'])],
            'week' => ['nullable', Rule::in(['current', 'upcoming', 'previous', 'all'])],
            'week_start' => ['nullable', 'date_format:Y-m-d']]);
        $upcoming = $deliveryDay === null ? null : $this->weeks->upcoming($deliveryDay, app(BusinessClock::class)->today());
        $current = $upcoming === null ? null : ['start' => CarbonImmutable::parse($upcoming['start'])->subWeek()->toDateString(), 'end' => $upcoming['start']];
        $history = [];
        if ($current !== null) {
            foreach ($dates as $date) {
                $day = CarbonImmutable::parse($date);
                $start = $day->subDays(($day->isoWeekday() - $deliveryDay + 7) % 7)->toDateString();
                if ($start < $current['start']) {
                    $history[$start] = ['start' => $start, 'end' => CarbonImmutable::parse($start)->addWeek()->toDateString()];
                }
            }
        }
        krsort($history, SORT_STRING);
        $history = array_values($history);
        $week = $data['week'] ?? 'all';
        $historical = $week === 'previous' ? ($data['week_start'] ?? ($history[0]['start'] ?? '')) : '';
        if ($week === 'previous' && $historical !== '' && ! in_array($historical, array_column($history, 'start'), true)) {
            throw ValidationException::withMessages(['week_start' => 'Select an available previous delivery week.']);
        }
        $view = match ($week) {
            'current' => $current,
            'upcoming' => $upcoming,
            'previous' => $historical === '' ? null : ['start' => $historical, 'end' => CarbonImmutable::parse($historical)->addWeek()->toDateString()],
            default => null,
        };

        return ['filters' => ['search' => trim($data['search'] ?? ''), 'status' => $data['status'] ?? '', 'optimization' => $data['optimization'] ?? '', 'week' => $week, 'week_start' => $historical],
            'weeks' => ['current' => $current, 'upcoming' => $upcoming, 'previous' => $history], 'viewingPeriod' => $view];
    }
}
