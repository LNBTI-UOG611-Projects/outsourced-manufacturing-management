<?php

namespace App\Distribution;

use App\Manufacturing\DeliveryStockPlanning;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class DriverHandoverWeeks
{
    public function __construct(private readonly DeliveryStockPlanning $weeks) {}

    /** @param iterable<stdClass> $dates
     * @return array<string, mixed>
     */
    public function resolve(Request $request, iterable $dates): array
    {
        $data = $request->validate([
            'week' => ['nullable', Rule::in(['current', 'upcoming', 'previous', 'all'])],
            'week_start' => ['nullable', 'date_format:Y-m-d'],
            'direction' => ['nullable', Rule::in(['receive', 'deliver'])],
            'search' => ['nullable', 'string', 'max:180'],
            'assignment' => ['nullable', 'uuid'], 'stock' => ['nullable', 'uuid'],
            'page' => ['nullable', 'integer', 'between:1,1000000'],
        ]);
        $periods = $previous = [];
        foreach ($dates as $row) {
            $day = (int) $row->delivery_day;
            $upcoming = $this->weeks->upcoming($day);
            $current = ['start' => CarbonImmutable::parse($upcoming['start'])->subWeek()->toDateString(), 'end' => $upcoming['start']];
            $periods[$day] = compact('current', 'upcoming');
            $date = CarbonImmutable::parse($row->schedule_date);
            $start = $date->subDays(($date->isoWeekday() - $day + 7) % 7)->toDateString();
            if ($start < $current['start']) {
                $previous[$start] = ['start' => $start, 'end' => CarbonImmutable::parse($start)->addWeek()->toDateString()];
            }
        }
        krsort($previous);
        $week = $data['week'] ?? 'all';
        $start = $week === 'previous' ? ($data['week_start'] ?? array_key_first($previous) ?? '') : '';
        if ($start !== '' && ! isset($previous[$start])) {
            throw ValidationException::withMessages(['week_start' => 'Select an available previous delivery week.']);
        }

        return ['filters' => ['week' => $week, 'week_start' => $start, 'direction' => $data['direction'] ?? 'receive',
            'search' => trim($data['search'] ?? ''), 'assignment' => $data['assignment'] ?? '', 'stock' => $data['stock'] ?? ''],
            'periods' => $periods, 'previousWeeks' => array_values($previous)];
    }
}
