<?php

namespace App\Distribution;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class RoutePlanInput
{
    /** @return array{route_name: string, name_automatic: bool, driver_id: string, schedule_date: string, worker_ids: list<string>} */
    public static function validate(Request $request): array
    {
        $unexpected = array_diff(array_keys($request->except('_token', '_method')), ['route_name', 'name_automatic', 'driver_id', 'schedule_date', 'worker_ids']);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, 'This field is not accepted.'));
        }
        $data = $request->validate([
            'route_name' => ['required', 'string', 'max:180'], 'driver_id' => ['required', 'uuid'],
            'name_automatic' => ['sometimes', 'boolean'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'worker_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]);
        $name = trim($data['route_name']);
        if ($name === '') {
            throw ValidationException::withMessages(['route_name' => 'Enter a route name.']);
        }

        return ['route_name' => $name, 'name_automatic' => $request->boolean('name_automatic'), 'driver_id' => strtolower($data['driver_id']),
            'schedule_date' => $request->string('schedule_date')->toString(), 'worker_ids' => array_values(array_map(strtolower(...), $data['worker_ids']))];
    }

    /** @param array{start: string, end: string} $period */
    public static function deliveryDate(string $date, array $period): void
    {
        if ($date !== $period['start']) {
            throw ValidationException::withMessages(['schedule_date' => 'Select the upcoming zone delivery date. Refresh if the delivery week has changed.']);
        }
    }
}
