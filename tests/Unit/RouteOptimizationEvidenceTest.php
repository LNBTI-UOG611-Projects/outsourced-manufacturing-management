<?php

use App\Distribution\RouteOptimizationEvidence;
use App\Distribution\SupervisorRoutePlanning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config(['services.openrouteservice.cache_store' => 'array']);
    Cache::store('array')->flush();
    Http::preventStrayRequests();
});

function evidenceStops(): array
{
    return [['worker-a', 'worker-b', 'worker-c'], [SupervisorRoutePlanning::COMPANY,
        ['latitude' => 7.15, 'longitude' => 80.05], ['latitude' => 7.16, 'longitude' => 80.06], ['latitude' => 7.17, 'longitude' => 80.07]]];
}

function evidenceResult(): array
{
    return ['manual' => ['worker_ids' => ['worker-a', 'worker-b', 'worker-c'], 'distance_km' => 25.5, 'duration_seconds' => 1800],
        'optimized' => ['worker_ids' => ['worker-c', 'worker-a', 'worker-b'], 'distance_km' => 18.75, 'duration_seconds' => 1400]];
}

test('optimization classification compares complete saved order independently of accepting a UI suggestion', function () {
    [$ids, $points] = evidenceStops();
    $evidence = new RouteOptimizationEvidence;
    $evidence->remember($ids, $points, evidenceResult());
    $recommendedIds = ['worker-c', 'worker-a', 'worker-b'];
    $recommendedPoints = [$points[0], $points[3], $points[1], $points[2]];
    expect($evidence->savedState($ids, $points)['optimization_status'])->toBe('not_optimized')
        ->and($evidence->savedState($recommendedIds, $recommendedPoints))->toBe(['optimization_status' => 'optimized', 'planned_dist_km' => 18.75, 'estimated_duration_min' => 24]);
    Http::assertNothingSent();
});

test('a manual route matching an unchanged optimizer recommendation is optimized', function () {
    [$ids, $points] = evidenceStops();
    $result = evidenceResult();
    $result['optimized'] = $result['manual'];
    $evidence = new RouteOptimizationEvidence;
    $evidence->remember($ids, $points, $result);
    expect($evidence->savedState($ids, $points)['optimization_status'])->toBe('optimized');
});

test('recommendation evidence does not survive changed Workers coordinates origin or a different final order', function () {
    [$ids, $points] = evidenceStops();
    $evidence = new RouteOptimizationEvidence;
    $evidence->remember($ids, $points, evidenceResult());
    $changed = $points;
    $changed[1]['latitude'] = 7.18;
    $origin = $points;
    $origin[0]['latitude'] = 7.2;
    expect($evidence->savedState($ids, $changed)['optimization_status'])->toBe('not_optimized')
        ->and($evidence->savedState($ids, $origin)['optimization_status'])->toBe('not_optimized')
        ->and($evidence->savedState(['worker-a', 'worker-b'], array_slice($points, 0, 3))['optimization_status'])->toBe('not_optimized')
        ->and($evidence->savedState(['worker-a', 'worker-c', 'worker-b'], [$points[0], $points[1], $points[3], $points[2]])['optimization_status'])->toBe('not_optimized');
});

test('missing or expired optimizer evidence never triggers a new API call or guesses optimized status', function () {
    [$ids, $points] = evidenceStops();
    $evidence = new RouteOptimizationEvidence;
    expect($evidence->savedState($ids, $points)['optimization_status'])->toBe('not_optimized');
    $result = evidenceResult();
    $result['optimized'] = $result['manual'];
    $evidence->remember($ids, $points, $result);
    $this->travel(31)->minutes();
    expect($evidence->savedState($ids, $points)['optimization_status'])->toBe('not_optimized');
    Http::assertNothingSent();
});

test('road preview metrics alone do not prove optimization and malformed recommendations are ignored', function () {
    [$ids, $points] = evidenceStops();
    $evidence = new RouteOptimizationEvidence;
    $evidence->rememberPreview($ids, $points, ['distance_km' => 25.5, 'duration_seconds' => 1800]);
    $invalid = evidenceResult();
    $invalid['optimized']['worker_ids'] = ['worker-a', 'worker-a', 'worker-c'];
    $evidence->remember($ids, $points, $invalid);
    expect($evidence->savedState($ids, $points))->toBe(['optimization_status' => 'not_optimized', 'planned_dist_km' => 25.5, 'estimated_duration_min' => 30]);
});

test('another recommendation for identical stops cannot erase proof of an earlier accepted recommendation', function () {
    [$ids, $points] = evidenceStops();
    $evidence = new RouteOptimizationEvidence;
    $evidence->remember($ids, $points, evidenceResult());
    $other = evidenceResult();
    $other['optimized'] = $other['manual'];
    $evidence->remember($ids, $points, $other);
    expect($evidence->savedState(['worker-c', 'worker-a', 'worker-b'], [$points[0], $points[3], $points[1], $points[2]])['optimization_status'])->toBe('optimized')
        ->and($evidence->savedState($ids, $points)['optimization_status'])->toBe('optimized');
});
