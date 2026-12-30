<?php

use App\Distribution\OpenRouteServiceOptimization;
use App\Distribution\RoadPreviewUnavailable;
use App\Distribution\RoutePlanInput;
use App\Distribution\SupervisorRoutePlanning;
use App\Http\Controllers\Supervisor\RouteAssignmentController;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Tests\TestCase;

uses(TestCase::class);

test('weekly optimization returns the existing service JSON contract without saving or approving routes', function () {
    $planning = Mockery::mock(SupervisorRoutePlanning::class);
    $optimization = Mockery::mock(OpenRouteServiceOptimization::class);
    $request = Request::create('/supervisor/route-assignment/optimize-weekly', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['expected_week_start_date' => '2026-12-28', 'worker_ids' => ['worker-a'], 'routes' => []], JSON_THROW_ON_ERROR));
    $payload = ['routes' => [['key' => 'draft-a', 'worker_ids' => ['worker-a'], 'geometry' => ['type' => 'LineString', 'coordinates' => [[80.1, 7.1], [80.2, 7.2]]], 'distance_km' => 12.5, 'duration_seconds' => 900]], 'stock_expected' => [], 'note' => 'Road-distance suggestion'];
    $planning->shouldReceive('suggestWeeklyRoutes')->with($request, $optimization)->once()->andReturn($payload);
    $planning->shouldNotReceive('create');
    $planning->shouldNotReceive('transition');
    $response = (new RouteAssignmentController($planning))->optimizeWeekly($request, $optimization);
    expect($response->getStatusCode())->toBe(200)->and($response->getData(true))->toBe($payload)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('weekly optimization preserves safe failure status and retry headers without falling through to route creation', function () {
    $planning = Mockery::mock(SupervisorRoutePlanning::class);
    $optimization = Mockery::mock(OpenRouteServiceOptimization::class);
    $request = Request::create('/supervisor/route-assignment/optimize-weekly', 'POST');
    $planning->shouldReceive('suggestWeeklyRoutes')->with($request, $optimization)->once()
        ->andThrow(new RoadPreviewUnavailable('Routing quota reached. Your planning selections are preserved.', 429, 30));
    $planning->shouldNotReceive('create');
    $planning->shouldNotReceive('transition');
    $response = (new RouteAssignmentController($planning))->optimizeWeekly($request, $optimization);
    expect($response->getStatusCode())->toBe(429)->and($response->headers->get('Retry-After'))->toBe('30')
        ->and($response->getData(true))->toBe(['message' => 'Routing quota reached. Your planning selections are preserved.']);
});

test('approval input requires explicit confirmation and the original route and journey versions', function () {
    $payload = ['confirmed' => true, 'expected' => ['route' => '41', 'assignment' => '42']];
    expect(RoutePlanInput::approval(Request::create('/', 'POST', $payload)))->toBe($payload);
    foreach ([['confirmed' => false], ['expected' => ['route' => '41']], ['expected' => ['route' => '0 OR TRUE', 'assignment' => '42']]] as $changes) {
        expect(fn () => RoutePlanInput::approval(Request::create('/', 'POST', array_replace($payload, $changes))))->toThrow(ValidationException::class);
    }
});

test('approval NET assignment requires a specific stock and its full original quantity version', function () {
    $payload = ['confirmed' => true, 'expected' => ['route' => '41', 'assignment' => '42'], 'stock_id' => '00000000-0000-4000-8000-000000000001',
        'stock_expected' => ['outside_worker_id' => '00000000-0000-4000-8000-000000000002', 'net_type_id' => '00000000-0000-4000-8000-000000000003', 'week_start_date' => '2026-12-28', 'planned_quantity' => 20]];
    expect(RoutePlanInput::approval(Request::create('/', 'POST', $payload), assigning: true))->toBe($payload);
    unset($payload['stock_expected']['planned_quantity']);
    expect(fn () => RoutePlanInput::approval(Request::create('/', 'POST', $payload), assigning: true))->toThrow(ValidationException::class);
});

test('the legacy stop editor adapts JSON input without losing the actor or mutating the original request', function () {
    $request = Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['workers' => ['original'], 'version' => '1'], JSON_THROW_ON_ERROR));
    $actor = new User;
    $request->setUserResolver(fn () => $actor);
    $payload = ['worker_ids' => ['replacement'], 'expected' => ['route' => '1', 'assignment' => '2']];
    $copy = RoutePlanInput::withPayload($request, $payload);
    expect($copy->all())->toBe($payload)->and($copy->user())->toBe($actor)
        ->and($request->all())->toBe(['workers' => ['original'], 'version' => '1']);
});

test('guided route saves return the actual assignment identifier without creating another orchestration service', function () {
    $planning = Mockery::mock(SupervisorRoutePlanning::class);
    $request = Request::create('/', 'POST');
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('X-IOMDMS-Planning', 'guided');
    $planning->shouldReceive('create')->with($request)->once()->andReturn('saved-assignment');
    $response = (new RouteAssignmentController($planning))->store($request);
    expect($response)->toBeInstanceOf(JsonResponse::class)
        ->and($response->getStatusCode())->toBe(201)
        ->and($response->getData(true))->toBe(['assignment_id' => 'saved-assignment']);
});

test('upcoming route saves use one complete reviewed payload and never call the legacy single-route save', function () {
    $planning = Mockery::mock(SupervisorRoutePlanning::class);
    $request = Request::create('/supervisor/route-assignment/save-upcoming', 'POST');
    $planning->shouldReceive('saveUpcomingRoutes')->with($request)->once()->andReturn([
        '00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002',
    ]);
    $planning->shouldNotReceive('create');
    $planning->shouldNotReceive('transition');

    $response = (new RouteAssignmentController($planning))->saveUpcoming($request);

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getData(true)['assignment_ids'])->toHaveCount(2)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('upcoming route input rejects missing confirmation, duplicate stops and unexpected route fields', function () {
    $worker = '00000000-0000-4000-8000-000000000001';
    $route = ['key' => '00000000-0000-4000-8000-000000000002', 'route_name' => 'Veyangoda R01',
        'name_automatic' => false, 'driver_id' => '00000000-0000-4000-8000-000000000003',
        'vehicle_id' => '00000000-0000-4000-8000-000000000004', 'worker_ids' => [$worker]];
    $payload = ['expected_week_start_date' => '2027-01-04', 'confirmed' => true, 'routes' => [$route]];
    expect(RoutePlanInput::upcomingRoutes(Request::create('/', 'POST', $payload)))->toBe($payload);
    foreach ([
        [...$payload, 'confirmed' => false],
        [...$payload, 'routes' => [[...$route, 'worker_ids' => [$worker, $worker]]]],
        [...$payload, 'routes' => [[...$route, 'status' => 'approved']]],
    ] as $invalid) {
        expect(fn () => RoutePlanInput::upcomingRoutes(Request::create('/', 'POST', $invalid)))->toThrow(ValidationException::class);
    }
});

test('JSON planning props require explicit guided opt in and preserve normal Inertia rendering', function () {
    $planning = Mockery::mock(SupervisorRoutePlanning::class);
    $request = Request::create('/');
    $request->headers->set('Accept', 'application/json');
    $planning->shouldReceive('index')->with($request)->twice()->andReturn(['workers' => [], 'drivers' => []]);
    $controller = new RouteAssignmentController($planning);
    expect($controller->index($request))->toBeInstanceOf(Response::class);
    $request->headers->set('X-IOMDMS-Planning', 'guided');
    expect($controller->index($request))->toBeInstanceOf(JsonResponse::class);
});
