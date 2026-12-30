<?php

namespace App\Distribution;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;

final class RoutePlanInput
{
    /** @return array<string, mixed> */
    public static function upcomingRoutes(Request $request): array
    {
        return $request->validate([
            'expected_week_start_date' => ['required', 'date_format:Y-m-d'],
            'confirmed' => ['required', 'accepted'],
            'routes' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'routes.*' => ['required', 'array:key,route_name,name_automatic,driver_id,vehicle_id,worker_ids,expected'],
            'routes.*.key' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.route_name' => ['required', 'string', 'max:180'],
            'routes.*.name_automatic' => ['required', 'boolean'],
            'routes.*.driver_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.vehicle_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.worker_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'routes.*.worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.expected' => ['sometimes', 'array:route,assignment'],
            'routes.*.expected.route' => ['required_with:routes.*.expected', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            'routes.*.expected.assignment' => ['required_with:routes.*.expected', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function weeklyConfiguration(Request $request): array
    {
        return $request->validate([
            'expected_week_start_date' => ['required', 'date_format:Y-m-d'], 'editing_assignment_id' => ['nullable', 'uuid'],
            'worker_ids' => ['required', 'array', 'list', 'min:1', 'max:1000'], 'worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes' => ['required', 'array', 'list', 'min:1'], 'routes.*' => ['required', 'array:key,driver_id,vehicle_id,worker_ids'],
            'routes.*.key' => ['required', 'uuid', 'distinct:ignore_case'], 'routes.*.driver_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.vehicle_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'routes.*.worker_ids' => ['sometimes', 'array', 'list'], 'routes.*.worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'selected_route_keys' => ['sometimes', 'array', 'list', 'min:1'], 'selected_route_keys.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'planning_mode' => ['nullable', 'in:stops'],
            'editing_assignment_ids' => ['sometimes', 'array', 'list'],
            'editing_assignment_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $routes
     * @param  list<string>  $selectedKeys
     * @param  list<string>  $requiredWorkerIds
     * @return array{worker_ids: list<string>, route_keys: list<string>}
     */
    public static function selectedStopPool(array $routes, array $selectedKeys, array $requiredWorkerIds): array
    {
        $selected = array_map(strtolower(...), $selectedKeys);
        $configured = array_map(fn (array $route): string => strtolower($route['key']), $routes);
        if ($selected === [] || count(array_unique($selected)) !== count($selected) || array_diff($selected, $configured) !== []) {
            throw ValidationException::withMessages(['routes' => 'Select only configured editable routes for optimization.']);
        }

        $assigned = [];
        $fixed = [];
        foreach ($routes as $route) {
            if (! isset($route['worker_ids']) || ! is_array($route['worker_ids'])) {
                throw ValidationException::withMessages(['routes' => 'Review the current Worker assignments before optimizing selected routes.']);
            }
            foreach ($route['worker_ids'] as $workerId) {
                $workerId = strtolower($workerId);
                if (! in_array($workerId, $requiredWorkerIds, true) || isset($assigned[$workerId])) {
                    throw ValidationException::withMessages(['workers' => 'A Worker must belong to at most one editable route.']);
                }
                $assigned[$workerId] = true;
                if (! in_array(strtolower($route['key']), $selected, true)) {
                    $fixed[$workerId] = true;
                }
            }
        }

        $pool = array_values(array_diff($requiredWorkerIds, array_keys($fixed)));
        if (count($pool) < count($selected)) {
            throw ValidationException::withMessages(['routes' => 'Each selected route needs at least one eligible Worker.']);
        }
        if (count($selected) === 1) {
            $selectedRoute = array_values(array_filter($routes,
                fn (array $route): bool => strtolower($route['key']) === $selected[0]))[0];
            $current = array_values(array_map(strtolower(...), $selectedRoute['worker_ids']));
            $comparison = $pool;
            sort($current);
            sort($comparison);
            if ($current !== $comparison) {
                throw ValidationException::withMessages(['workers' => 'Assign all remaining Workers before optimizing a single route.']);
            }
        }

        return ['worker_ids' => $pool, 'route_keys' => array_values(array_filter($configured,
            fn (string $key): bool => in_array($key, $selected, true)))];
    }

    /** @param array<string, mixed> $payload */
    public static function withPayload(Request $request, array $payload): Request
    {
        $copy = $request->duplicate(null, $payload);
        if ($request->isJson()) {
            $copy->setJson(new InputBag($payload));
        }

        return $copy;
    }

    /** @return array<string, mixed> */
    public static function approval(Request $request, bool $assigning = false): array
    {
        return $request->validate([
            'confirmed' => ['required', 'accepted'],
            'expected' => ['required', 'array:route,assignment'],
            'expected.route' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            'expected.assignment' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            ...($assigning ? [
                'stock_id' => ['required', 'uuid'],
                'stock_expected' => ['required', 'array:outside_worker_id,net_type_id,week_start_date,planned_quantity'],
                'stock_expected.outside_worker_id' => ['required', 'uuid'],
                'stock_expected.net_type_id' => ['required', 'uuid'],
                'stock_expected.week_start_date' => ['required', 'date_format:Y-m-d'],
                'stock_expected.planned_quantity' => ['required', 'integer', 'min:1'],
            ] : []),
        ]);
    }

    /** @return array{route_name: string, name_automatic: bool, driver_id: string, schedule_date: string, worker_ids: list<string>, expected_vehicle_id?: string, stock_expected?: list<array{outside_worker_id: string, stock_id: string, version: string}>, expected?: array{route: string, assignment: string}} */
    public static function validate(Request $request, bool $editing = false): array
    {
        $unexpected = array_diff(array_keys($request->except('_token', '_method')), ['route_name', 'name_automatic', 'driver_id', 'schedule_date', 'worker_ids', 'expected_vehicle_id', 'stock_expected', ...($editing ? ['expected'] : [])]);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, 'This field is not accepted.'));
        }
        $data = $request->validate([
            'route_name' => ['required', 'string', 'max:180'], 'driver_id' => ['required', 'uuid'],
            'name_automatic' => ['sometimes', 'boolean'],
            'schedule_date' => ['required', 'date_format:Y-m-d'],
            'worker_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'expected_vehicle_id' => ['sometimes', 'required', 'uuid'],
            'stock_expected' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:100'],
            'stock_expected.*' => ['required', 'array:outside_worker_id,stock_id,version'],
            'stock_expected.*.outside_worker_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'stock_expected.*.stock_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'stock_expected.*.version' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            ...($editing ? [
                'expected' => ['required', 'array:route,assignment'],
                'expected.route' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
                'expected.assignment' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            ] : []),
        ]);
        $name = trim($data['route_name']);
        if ($name === '') {
            throw ValidationException::withMessages(['route_name' => 'Enter a route name.']);
        }

        return ['route_name' => $name, 'name_automatic' => $request->boolean('name_automatic'), 'driver_id' => strtolower($data['driver_id']),
            'schedule_date' => $request->string('schedule_date')->toString(), 'worker_ids' => array_values(array_map(strtolower(...), $data['worker_ids'])),
            ...(isset($data['expected_vehicle_id']) ? ['expected_vehicle_id' => strtolower($data['expected_vehicle_id'])] : []),
            ...(isset($data['stock_expected']) ? ['stock_expected' => $data['stock_expected']] : []), ...($editing ? ['expected' => $data['expected']] : [])];
    }

    /** @param array{start: string, end: string} $period */
    public static function deliveryDate(string $date, array $period): void
    {
        if ($date !== $period['start']) {
            throw ValidationException::withMessages(['schedule_date' => 'Select the upcoming zone delivery date. Refresh if the delivery week has changed.']);
        }
    }
}
