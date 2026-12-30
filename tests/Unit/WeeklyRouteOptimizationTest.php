<?php

use App\Distribution\OpenRouteServiceDirections;
use App\Distribution\OpenRouteServiceOptimization;
use App\Distribution\RoadDistanceStopOrder;
use App\Distribution\RoadPreviewUnavailable;
use App\Distribution\RoutePlanInput;
use App\Distribution\SupervisorRoutePlanning;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.openrouteservice.key' => 'synthetic-weekly-key', 'services.openrouteservice.base_url' => 'https://weekly.test', 'services.openrouteservice.cache_store' => 'array', 'services.openrouteservice.ca_bundle' => null]);
    Cache::store('array')->flush();
    Http::preventStrayRequests();
});

function weeklyMatrix(int $workers): array
{
    return array_map(fn (int $from): array => array_map(fn (int $to): float => $from === $to ? 0.0 : (float) (100 + abs($from - $to) * 100), range(0, $workers)), range(0, $workers));
}

test('selected route optimization keeps unselected stops fixed and includes unassigned Workers in its pool', function () {
    $routes = [
        ['key' => 'selected-a', 'worker_ids' => ['worker-a']],
        ['key' => 'fixed', 'worker_ids' => ['worker-b']],
        ['key' => 'selected-b', 'worker_ids' => ['worker-c']],
    ];

    $pool = RoutePlanInput::selectedStopPool($routes, ['selected-a', 'selected-b'], ['worker-a', 'worker-b', 'worker-c', 'worker-d']);

    expect($pool)->toBe(['worker_ids' => ['worker-a', 'worker-c', 'worker-d'], 'route_keys' => ['selected-a', 'selected-b']]);
    expect(fn () => RoutePlanInput::selectedStopPool($routes, ['selected-a'], ['worker-a', 'worker-b', 'worker-c', 'worker-d']))
        ->toThrow(ValidationException::class);
    expect(fn () => RoutePlanInput::selectedStopPool($routes, ['unknown'], ['worker-a', 'worker-b', 'worker-c', 'worker-d']))
        ->toThrow(ValidationException::class);
    expect(fn () => RoutePlanInput::selectedStopPool([
        ['key' => 'selected-a', 'worker_ids' => ['worker-a']],
        ['key' => 'fixed', 'worker_ids' => ['worker-a']],
    ], ['selected-a'], ['worker-a']))->toThrow(ValidationException::class);
});

test('balanced road allocation covers each Worker once with near-equal stop counts at practical sizes', function (int $workers, int $routes) {
    $solver = new RoadDistanceStopOrder;
    $result = $solver->balanced(weeklyMatrix($workers), $routes, [0, ...array_fill(0, $workers, 25)]);
    $ids = array_merge(...$result);
    sort($ids);
    $counts = array_map(count(...), $result);
    expect($ids)->toBe(range(1, $workers))->and(count($result))->toBe($routes)
        ->and(min($counts))->toBeGreaterThan(0)->and(max($counts) - min($counts))->toBeLessThanOrEqual(2);
})->with([[10, 2], [24, 3], [50, 4], [101, 5]]);

test('geographic clusters stay together when road distances make cross-area travel expensive', function () {
    $matrix = array_map(fn (int $from): array => array_map(fn (int $to): float => $from === $to ? 0.0 : ($from === 0 || $to === 0 ? 1000.0 : (($from <= 4) === ($to <= 4) ? 100.0 : 20000.0)), range(0, 8)), range(0, 8));
    $result = (new RoadDistanceStopOrder)->balanced($matrix, 2, [0, ...array_fill(0, 8, 25)]);
    foreach ($result as $route) {
        expect(count(array_filter($route, fn (int $id): bool => $id <= 4)))->toBeIn([0, 4]);
    }
});

test('balancing reduces avoidable extreme road-distance and stop-count imbalance', function () {
    $matrix = weeklyMatrix(24);
    $quantities = [0, ...array_fill(0, 24, 25)];
    $solver = new RoadDistanceStopOrder;
    $bad = [range(1, 4), range(5, 24)];
    $baseline = array_sum(array_map(fn (array $route): float => $solver->distance($route, $matrix), $bad));
    $result = $solver->balanced($matrix, 2, $quantities);
    expect($solver->allocationScore($result, $matrix, $quantities, $baseline))->toBeLessThan($solver->allocationScore($bad, $matrix, $quantities, $baseline));
});

test('NET workload contributes to the fairness score independently of counts and road lengths', function () {
    $matrix = array_fill(0, 5, array_fill(0, 5, 100.0));
    $solver = new RoadDistanceStopOrder;
    expect($solver->allocationScore([[1, 3], [2, 4]], $matrix, [0, 100, 100, 1, 1], 400.0))
        ->toBeLessThan($solver->allocationScore([[1, 2], [3, 4]], $matrix, [0, 100, 100, 1, 1], 400.0));
});

test('weekly suggestions use actual provider geometry and cache repeated matrix and directions calls', function () {
    Http::fake([
        'weekly.test/v2/matrix/*' => Http::response(['distances' => weeklyMatrix(4)]),
        'weekly.test/v2/directions/*' => fn (OutgoingRequest $request) => Http::response(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => $request['coordinates']], 'properties' => ['summary' => ['distance' => 12345, 'duration' => 987]]]]]),
    ]);
    $ids = ['w1', 'w2', 'w3', 'w4'];
    $points = [SupervisorRoutePlanning::COMPANY, ...array_map(fn (int $i): array => ['latitude' => 7.1 + $i / 100, 'longitude' => 80.1], range(1, 4))];
    $result = app(OpenRouteServiceOptimization::class)->suggestRoutes($ids, $points, ['a', 'b'], [0, 25, 25, 25, 25]);
    expect(count($result['routes']))->toBe(2);
    foreach ($result['routes'] as $route) {
        expect($route['distance_km'])->toBe(12.345)->and($route['duration_seconds'])->toBe(987.0)->and($route['geometry']['type'])->toBe('LineString');
    }
    app(OpenRouteServiceOptimization::class)->suggestRoutes($ids, $points, ['a', 'b'], [0, 25, 25, 25, 25]);
    Http::assertSentCount(3);
    expect(json_encode($result))->not->toContain('synthetic-weekly-key');
});

test('provider failure and unreachable road matrices never yield fabricated suggestions', function (int $status, mixed $distances) {
    Http::fake(['weekly.test/v2/matrix/*' => Http::response(['distances' => $distances], $status)]);
    expect(fn () => app(OpenRouteServiceOptimization::class)->suggestRoutes(['w1'], [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.2, 'longitude' => 80.1]], ['a'], [0, 25]))->toThrow(RoadPreviewUnavailable::class);
})->with([[429, null], [500, null], [200, [[0, null], [1, 0]]]]);

test('large weekly plans batch road matrices within provider limits and preserve every stop', function () {
    $blocks = 0;
    Http::fake([
        'weekly.test/v2/matrix/*' => function (OutgoingRequest $request) use (&$blocks) {
            $blocks++;
            expect(count($request['sources']) * count($request['destinations']))->toBeLessThanOrEqual(2500);
            $distances = [];
            foreach ($request['sources'] as $source) {
                $row = [];
                foreach ($request['destinations'] as $destination) {
                    $row[] = (float) (100 + abs($request['locations'][$source][0] - $request['locations'][$destination][0]) * 10000);
                }
                $distances[] = $row;
            }

            return Http::response(['distances' => $distances]);
        },
        'weekly.test/v2/directions/*' => fn (OutgoingRequest $request) => Http::response(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => $request['coordinates']], 'properties' => ['summary' => ['distance' => 10000, 'duration' => 600]]]]]),
    ]);
    $ids = array_map(fn (int $id): string => 'worker-'.$id, range(1, 101));
    $points = [SupervisorRoutePlanning::COMPANY, ...array_map(fn (int $id): array => ['latitude' => 7.15, 'longitude' => 80.05 + $id / 10000], range(1, 101))];
    $result = app(OpenRouteServiceOptimization::class)->suggestRoutes($ids, $points, ['a', 'b', 'c', 'd', 'e'], [0, ...array_fill(0, 101, 25)]);
    $allocated = array_merge(...array_column($result['routes'], 'worker_ids'));
    sort($allocated);
    sort($ids);
    expect($allocated)->toBe($ids)->and($blocks)->toBe(9);
});

test('long road previews preserve segment continuity without substituting straight-line distances', function () {
    Http::fake(['weekly.test/v2/directions/*' => function (OutgoingRequest $request) {
        expect(count($request['coordinates']))->toBeLessThanOrEqual(50);

        return Http::response(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => $request['coordinates']], 'properties' => ['summary' => ['distance' => 10000, 'duration' => 600]]]]]);
    }]);
    $points = [SupervisorRoutePlanning::COMPANY, ...array_map(fn (int $id): array => ['latitude' => 7.15, 'longitude' => 80.05 + $id / 10000], range(1, 60))];
    $result = app(OpenRouteServiceDirections::class)->preview($points);
    expect($result['distance_km'])->toBe(20.0)->and($result['duration_seconds'])->toBe(1200.0)->and(count($result['geometry']['coordinates']))->toBe(61);
    Http::assertSentCount(2);
});

test('configuration rejects duplicate Drivers vehicles or invalid dates before optimization', function (string $change) {
    $payload = ['expected_week_start_date' => '2026-12-28', 'worker_ids' => ['00000000-0000-4000-8000-000000000001'], 'routes' => [
        ['key' => '00000000-0000-4000-8000-000000000002', 'driver_id' => '00000000-0000-4000-8000-000000000003', 'vehicle_id' => '00000000-0000-4000-8000-000000000004'],
        ['key' => '00000000-0000-4000-8000-000000000005', 'driver_id' => '00000000-0000-4000-8000-000000000006', 'vehicle_id' => '00000000-0000-4000-8000-000000000007'],
    ]];
    if ($change === 'date') {
        $payload['expected_week_start_date'] = '2026-02-30';
    } else {
        $payload['routes'][1][$change] = $payload['routes'][0][$change];
    }
    expect(fn () => RoutePlanInput::weeklyConfiguration(Request::create('/', 'POST', $payload)))->toThrow(ValidationException::class);
})->with(['driver_id', 'vehicle_id', 'date']);

test('a transient matrix connection failure is retried once and the same road calculation succeeds', function () {
    $attempts = 0;
    Http::fake([
        'weekly.test/v2/matrix/*' => function () use (&$attempts) {
            $attempts++;

            return $attempts === 1 ? Http::failedConnection('sensitive-upstream-detail') : Http::response(['distances' => weeklyMatrix(2)]);
        },
        'weekly.test/v2/directions/*' => fn (OutgoingRequest $request) => Http::response(['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => $request['coordinates']], 'properties' => ['summary' => ['distance' => 12000, 'duration' => 900]]]]]),
    ]);
    $result = app(OpenRouteServiceOptimization::class)->suggestRoutes(['w1', 'w2'], [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.15, 'longitude' => 80.05], ['latitude' => 7.16, 'longitude' => 80.06]], ['a', 'b'], [0, 25, 25]);
    expect($attempts)->toBe(2)->and(count($result['routes']))->toBe(2)->and($result['routes'][0]['distance_km'])->toBe(12.0);
});

test('persistent connection failure stops after two attempts with sanitized context-specific feedback', function () {
    $attempts = 0;
    Http::fake(['weekly.test/v2/matrix/*' => function () use (&$attempts) {
        $attempts++;

        return Http::failedConnection('synthetic-weekly-key');
    }]);
    try {
        app(OpenRouteServiceOptimization::class)->suggestRoutes(['w1'], [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.15, 'longitude' => 80.05]], ['a'], [0, 25]);
        $this->fail('Expected bounded connection failure.');
    } catch (RoadPreviewUnavailable $exception) {
        expect($attempts)->toBe(2)->and($exception->status)->toBe(503)
            ->and($exception->getMessage())->toContain('planning selections are preserved')->not->toContain('manual route', 'synthetic-weekly-key')
            ->and($exception->getPrevious())->toBeNull();
    }
});

test('TLS validation and timeout diagnostics exclude upstream messages credentials and exceptions', function (int $code, string $category, int $status) {
    Log::spy();
    $upstream = new ConnectException('cURL error '.$code.': secret-key-in-error', new GuzzleHttp\Psr7\Request('POST', 'https://weekly.test'));
    $exception = new ConnectionException('secret-key-in-error', 0, $upstream);
    $result = OpenRouteServiceDirections::connectionFailure($exception, 'matrix');
    expect($result->status)->toBe($status)->and($result->getMessage())->not->toContain('secret-key-in-error')
        ->and($result->getPrevious())->toBeNull()
        ->and(OpenRouteServiceDirections::transientConnection($exception))->toBe($code !== 60);
    Log::shouldHaveReceived('notice')->once()->with('ORS preview request failed.', ['operation' => 'matrix', 'category' => $category, 'transport_code' => $code]);
})->with([[60, 'tls', 503], [28, 'timeout', 504], [7, 'connect', 503], [6, 'dns', 503]]);

test('authentication and quota rejections are not repeatedly submitted to the routing provider', function (int $status, string $expected) {
    Http::fake(['weekly.test/v2/matrix/*' => Http::response(['error' => 'synthetic-weekly-key'], $status)]);
    try {
        app(OpenRouteServiceOptimization::class)->suggestRoutes(['w1'], [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.15, 'longitude' => 80.05]], ['a'], [0, 25]);
        $this->fail('Expected provider rejection.');
    } catch (RoadPreviewUnavailable $exception) {
        expect($exception->getMessage())->toContain($expected)->not->toContain('synthetic-weekly-key');
    }
    Http::assertSentCount(1);
})->with([[401, 'rejected access'], [403, 'rejected access'], [429, 'quota reached']]);
