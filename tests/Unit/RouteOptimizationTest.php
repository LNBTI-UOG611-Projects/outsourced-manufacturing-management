<?php

use App\Distribution\OpenRouteServiceOptimization;
use App\Distribution\RoadDistanceStopOrder;
use App\Distribution\RoadPreviewUnavailable;
use App\Distribution\SupervisorRoutePlanning;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.openrouteservice.key' => 'synthetic-optimization-key', 'services.openrouteservice.base_url' => 'https://ors.test',
        'services.openrouteservice.cache_store' => 'array', 'services.openrouteservice.ca_bundle' => null]);
    Cache::store('array')->flush();
    Http::preventStrayRequests();
});

function optimizationPoints(): array
{
    return [SupervisorRoutePlanning::COMPANY, ['latitude' => 7.15, 'longitude' => 80.05], ['latitude' => 7.16, 'longitude' => 80.06], ['latitude' => 7.17, 'longitude' => 80.07]];
}

function optimizationIds(): array
{
    return ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002', '00000000-0000-4000-8000-000000000003'];
}

function optimizationMatrix(): array
{
    return [[0.0, 90.0, 80.0, 5.0], [40.0, 0.0, 5.0, 30.0], [10.0, 50.0, 0.0, 90.0], [20.0, 5.0, 60.0, 0.0]];
}

function optimizationDirections(Request $request, bool $worse = false): array
{
    $manual = $request['coordinates'][1] === [80.05, 7.15];

    return ['features' => [['geometry' => ['type' => 'LineString', 'coordinates' => $request['coordinates']],
        'properties' => ['summary' => ['distance' => $manual ? 20000 : ($worse ? 30000 : 15000), 'duration' => $manual ? 1200 : 1500]]]]];
}

test('distance search fixes the warehouse at the start and allows the final Worker to differ from manual order', function () {
    $solver = new RoadDistanceStopOrder;
    $order = $solver->suggest(optimizationMatrix());
    expect($order)->toBe([3, 1, 2])->and($solver->distance($order, optimizationMatrix()))->toBe(15.0);
});

test('distance search uses asymmetric road distances rather than assuming reversible roads', function () {
    $matrix = [[0.0, 1.0, 2.0], [1.0, 0.0, 100.0], [1.0, 2.0, 0.0]];
    expect((new RoadDistanceStopOrder)->suggest($matrix))->toBe([2, 1]);
});

test('large stop lists use a bounded distance heuristic without dropping stops or increasing matrix cost', function () {
    $matrix = [];
    for ($from = 0; $from < 15; $from++) {
        $row = [];
        for ($to = 0; $to < 15; $to++) {
            $row[] = (float) abs($from - $to);
        }
        $matrix[] = $row;
    }
    $solver = new RoadDistanceStopOrder;
    $order = $solver->suggest($matrix);
    $sorted = $order;
    sort($sorted);
    expect($sorted)->toBe(range(1, 14))->and($solver->distance($order, $matrix))->toBeLessThanOrEqual(14.0);
});

test('optimization sends road distances as custom costs with an open ending and preserves all selected Workers', function () {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => optimizationMatrix()]),
        'https://ors.test/optimization' => Http::response(['code' => 0, 'unassigned' => [], 'routes' => [['steps' => [
            ['type' => 'start', 'location_index' => 0], ['type' => 'job', 'id' => 3], ['type' => 'job', 'id' => 1], ['type' => 'job', 'id' => 2], ['type' => 'end'],
        ]]]]),
    ]);
    $result = app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ors.test/optimization'
        && $request->hasHeader('Authorization', 'synthetic-optimization-key') && $request['vehicles'] === [['id' => 1, 'profile' => 'driving-car', 'start_index' => 0]]
        && $request['matrix'][0] === [0, 90, 80, 5] && count($request['jobs']) === 3);
    expect($result['optimized']['worker_ids'])->toBe([optimizationIds()[2], optimizationIds()[0], optimizationIds()[1]])
        ->and($result['manual']['worker_ids'])->toBe(optimizationIds())->and($result['improved'])->toBeTrue()
        ->and($result['optimized']['distance_km'])->toBe(15.0)->and($result['optimized']['duration_seconds'])->toBe(1500.0)
        ->and(json_encode($result))->not->toContain('synthetic-optimization-key');
    app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
    Http::assertSentCount(4);
});

test('unsupported optimization service falls back to road-distance search rather than silently optimizing time', function () {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => optimizationMatrix()]),
        'https://ors.test/optimization' => Http::response([], 404),
    ]);
    $result = app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
    expect($result['optimized']['worker_ids'])->toBe([optimizationIds()[2], optimizationIds()[0], optimizationIds()[1]])
        ->and($result['method'])->toContain('road-distance matrix')->and($result['improved'])->toBeTrue();
});

test('an incomplete provider assignment never adds removes or duplicates Workers', function () {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => optimizationMatrix()]),
        'https://ors.test/optimization' => Http::response(['code' => 0, 'unassigned' => [['id' => 2]], 'routes' => []]),
    ]);
    $result = app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
    $ids = $result['optimized']['worker_ids'];
    sort($ids);
    expect($ids)->toBe(optimizationIds());
});

test('actual road geometry and distance are checked and a worse candidate is discarded', function () {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request, true)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => optimizationMatrix()]),
        'https://ors.test/optimization' => Http::response([], 404),
    ]);
    $result = app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
    expect($result['improved'])->toBeFalse()->and($result['optimized'])->toBe($result['manual']);
});

test('unreachable matrix entries never become zero-distance shortcuts', function () {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => [[0, null], [null, 0]]]),
    ]);
    expect(fn () => app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints()))->toThrow(RoadPreviewUnavailable::class);
    Http::assertSentCount(2);
});

test('optimization quota and server errors preserve manual fallback and do not expose provider diagnostics', function (int $status) {
    Http::fake([
        'https://ors.test/v2/directions/driving-car/geojson' => fn (Request $request) => Http::response(optimizationDirections($request)),
        'https://ors.test/v2/matrix/driving-car' => Http::response(['distances' => optimizationMatrix()]),
        'https://ors.test/optimization' => Http::response(['error' => 'synthetic-optimization-key'], $status, ['Retry-After' => '5']),
    ]);
    try {
        app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), optimizationPoints());
        $this->fail('Expected safe provider failure.');
    } catch (RoadPreviewUnavailable $exception) {
        expect($exception->status)->toBe($status === 429 ? 429 : 502)
            ->and($exception->getMessage())->not->toContain('synthetic-optimization-key');
        if ($status === 429) {
            expect($exception->retryAfter)->toBe(5);
        }
    }
})->with([429, 500, 503]);

test('optimization rejects duplicate Workers and changed warehouse before issuing requests', function () {
    $ids = optimizationIds();
    $ids[1] = $ids[0];
    expect(fn () => app(OpenRouteServiceOptimization::class)->suggest($ids, optimizationPoints()))->toThrow(RoadPreviewUnavailable::class);
    $points = optimizationPoints();
    $points[0]['latitude'] = 0.0;
    expect(fn () => app(OpenRouteServiceOptimization::class)->suggest(optimizationIds(), $points))->toThrow(RoadPreviewUnavailable::class);
    Http::assertNothingSent();
});
