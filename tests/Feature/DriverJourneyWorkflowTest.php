<?php

use App\Distribution\DriverStopArrival;
use App\Distribution\JourneyProgress;
use App\Distribution\OpenRouteServiceDirections;
use App\Distribution\SupervisorRoutePlanning;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false]);
});
afterEach(fn () => $this->travelBack());

function journeyWorkflowFixture(): array
{
    $f = routeDeliveryFixture(25);
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    $f['stock']->forceFill(['status' => 'nets_assigned', 'net_type_id' => $f['net']->getKey()])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);

    return $f;
}
function finalizeJourneyReceipt($test, array $f, int $count = 25): void
{
    $id = (string) Str::uuid();
    $test->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), ['submission_id' => $id, 'confirmed' => true, 'item_ids' => $f['items']])->assertRedirect();
    confirmCustodyOffer($test, $id, $f['driver'], array_slice($f['items'], 0, $count));
}
function journeyGps(array $override = []): array
{
    return array_replace(['confirmed' => true, 'latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => now()->toIso8601String()], $override);
}

test('route selection is mandatory and exposes only approved personal journeys and ordered stops', function () {
    $f = journeyWorkflowFixture();
    $this->actingAs($f['driver'])->get(route('driver.routes.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('driver/routes')->where('selectedRoute', null)->has('stops', 0)->has('routes', 1));
    $this->get(route('driver.routes.index', ['assignment' => $f['journey'], 'week' => 'all']))->assertInertia(fn (Assert $page) => $page->where('selectedRoute.assign_id', $f['journey'])->where('selectedRoute.can_start', false)->where('stops.0.stop_sequence', 1)->where('stops.0.receipt_status', 'Pending')->missing('selectedRoute.driver_agreement_id'));
    $this->get(route('driver.routes.map', (string) Str::uuid()))->assertNotFound();
    $other = User::factory()->create(['role' => 'delivery_staff']);
    $this->actingAs($other)->getJson(route('driver.routes.map', $f['journey']))->assertForbidden();
});

test('full and finalized partial receipts allow one atomic idempotent journey start without manufacturing or route approval changes', function (int $received) {
    $f = journeyWorkflowFixture();
    $start = route('driver.routes.start', $f['journey']);
    $this->actingAs($f['driver'])->post($start, ['confirmed' => true])->assertSessionHasErrors('operation');
    finalizeJourneyReceipt($this, $f, $received);
    $this->get(route('driver.routes.index', ['assignment' => $f['journey'], 'week' => 'all']))->assertInertia(fn (Assert $page) => $page->where('selectedRoute.can_start', true));
    $this->post($start, ['confirmed' => true])->assertRedirect(route('driver.routes.map', $f['journey']));
    $timestamp = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at');
    $this->travel(1)->seconds();
    $this->post($start, ['confirmed' => true])->assertRedirect();
    expect(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at'))->toBe($timestamp)
        ->and(DB::table('iomdms.audit_logs')->where('action', 'journey.started')->where('entity_id', $f['journey'])->count())->toBe(1);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $f['route'], 'status' => 'approved']);
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $f['stock']->getKey(), 'status' => 'nets_assigned']);
    expect(DB::table('iomdms.stock_items')->whereIn('item_id', $f['items'])->where('progress_percent', 0)->count())->toBe(25);
    $this->get(route('driver.routes.map', $f['journey']))->assertOk()->assertInertia(fn (Assert $page) => $page->component('driver/journey-map')->where('selectedRoute.status', 'in_progress'));
})->with([25, 24]);

test('pending receipts future dates and another active journey prevent start', function () {
    $f = journeyWorkflowFixture();
    $offer = (string) Str::uuid();
    $this->actingAs($f['supervisor'])->post(route('supervisor.stock-custody.issue', [$f['journey'], $f['stock']->getKey()]), ['submission_id' => $offer, 'confirmed' => true, 'item_ids' => $f['items']])->assertRedirect();
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    confirmCustodyOffer($this, $offer, $f['driver'], $f['items']);
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-14']);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-07']);
    DB::table('iomdms.route_assignments')->insert(['route_id' => $f['route'], 'delivery_staff_id' => $f['driver']->getKey(), 'vehicle_id' => $f['vehicle'], 'schedule_date' => '2026-12-07', 'status' => 'in_progress', 'started_at' => now()]);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
});

test('GPS arrival rejects missing stale future inaccurate and distant readings then records one authorized arrival', function () {
    $f = journeyWorkflowFixture();
    finalizeJourneyReceipt($this, $f);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $url = route('driver.routes.arrival', [$f['journey'], $f['stop']]);
    $this->postJson($url, ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude', 'accuracy', 'captured_at']);
    foreach ([['captured_at' => now()->subSeconds(61)->toIso8601String()], ['captured_at' => now()->addSecond()->toIso8601String()], ['accuracy' => 51], ['latitude' => 7.2], ['accuracy' => -1]] as $invalid) {
        $this->postJson($url, journeyGps($invalid))->assertUnprocessable();
    }
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'arrive']), ['confirmed' => true])->assertUnprocessable();
    DB::table('iomdms.outside_workers')->where('user_id', $f['worker']->getKey())->update(['latitude' => null, 'longitude' => null]);
    $this->postJson($url, journeyGps())->assertUnprocessable()->assertJsonValidationErrors('location');
    DB::table('iomdms.outside_workers')->where('user_id', $f['worker']->getKey())->update(['latitude' => 7.15, 'longitude' => 80.05]);
    $other = journeyWorkflowFixture();
    $this->actingAs($other['driver'])->postJson($url, journeyGps())->assertNotFound();
    $this->actingAs($f['driver']);
    $this->assertDatabaseCount('iomdms.route_stop_visits', 0);
    $this->post($url, journeyGps())->assertRedirect(route('driver.stock-route.index', ['assignment' => $f['journey'], 'week' => 'all', 'stock' => $f['stock']->getKey()]));
    $this->post($url, journeyGps())->assertRedirect();
    $this->assertDatabaseCount('iomdms.route_stop_visits', 1);
    $this->assertDatabaseHas('iomdms.route_stop_visits', ['route_assignment_id' => $f['journey'], 'route_stop_id' => $f['stop'], 'status' => 'arrived', 'departed_at' => null]);
    $this->assertDatabaseCount('iomdms.location_updates', 0);
    $progress = JourneyProgress::forAssignments([$f['journey']])[$f['journey']];
    expect($progress['completed'])->toBe(0)->and($progress['current_number'])->toBe(1);
});

test('simulation is explicitly local opt-in only and never writes GPS telemetry', function () {
    $f = journeyWorkflowFixture();
    finalizeJourneyReceipt($this, $f, 24);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $url = route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]);
    $this->post($url, ['confirmed' => true, 'simulate' => true])->assertForbidden();
    config(['driver_journey.simulate_arrival' => true]);
    expect(app(DriverStopArrival::class)->simulationAllowed())->toBeTrue();
    $this->post($url, ['confirmed' => true])->assertRedirect();
    $this->post($url, ['confirmed' => true])->assertRedirect();
    $this->assertDatabaseCount('iomdms.route_stop_visits', 1);
    $this->assertDatabaseCount('iomdms.location_updates', 0);
    expect(DB::table('iomdms.audit_logs')->where('action', 'journey.arrival_simulated')->count())->toBe(1);
    $this->app->instance('env', 'production');
    expect(app(DriverStopArrival::class)->simulationAllowed())->toBeFalse();
    expect(fn () => app(DriverStopArrival::class)->confirm(tap(custodySessionRequest($f['driver']->getKey()), fn ($request) => $request->merge(['confirmed' => true])), $f['journey'], $f['stop'], true))->toThrow(HttpException::class);
    $this->app->instance('env', 'testing');
});

test('only the correct next stop may arrive and Supervisor progress counts completion not arrival', function () {
    $f = journeyWorkflowFixture();
    finalizeJourneyReceipt($this, $f);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $worker = User::factory()->create(['role' => 'outside_worker']);
    DB::table('iomdms.company_staff')->insert(['user_id' => $worker->getKey(), 'employee_code' => 'OW-'.Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->getKey(), 'zone_id' => $f['zone'], 'address' => 'Synthetic location', 'latitude' => 7.15, 'longitude' => 80.05]);
    $second = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $worker->getKey(), 'stop_sequence' => 2], 'stop_id');
    $this->postJson(route('driver.routes.arrival', [$f['journey'], $second]), journeyGps())->assertConflict();
    $this->post(route('driver.routes.arrival', [$f['journey'], $f['stop']]), journeyGps())->assertRedirect();
    expect(JourneyProgress::forAssignments([$f['journey']])[$f['journey']]['completed'])->toBe(0);
    $this->travel(1)->seconds();
    // Test fixture only: this task does not expose automatic completion.
    DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->update(['status' => 'completed', 'departed_at' => now()->toIso8601String()]);
    $progress = JourneyProgress::forAssignments([$f['journey']])[$f['journey']];
    expect($progress['completed'])->toBe(1)->and($progress['total'])->toBe(2)->and($progress['current_number'])->toBe(2)->and($progress['current_worker'])->toBe($worker->name);
    $this->actingAs($f['supervisor'])->get(route('supervisor.route-assignment.index', ['week' => 'all']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('assignments.data.0.status', 'in_progress')->where('assignments.data.0.route_status', 'approved')
            ->where('assignments.data.0.journey_progress.completed', 1)->where('assignments.data.0.journey_progress.total', 2));
});

test('directions use server-approved stop order and withhold ORS secrets', function () {
    $f = journeyWorkflowFixture();
    Http::preventStrayRequests();
    $this->mock(OpenRouteServiceDirections::class, function ($mock) {
        $mock->shouldReceive('preview')->once()->withArgs(fn ($points) => count($points) === 2 && $points[0] === SupervisorRoutePlanning::COMPANY && $points[1] === ['latitude' => 7.15, 'longitude' => 80.05])->andReturn(['geometry' => ['type' => 'LineString', 'coordinates' => [[80.103569, 7.120398], [80.05, 7.15]]], 'distance_km' => 1.0, 'duration_seconds' => 60.0]);
    });
    $this->actingAs($f['driver'])->getJson(route('driver.routes.directions', $f['journey']))->assertOk()->assertJsonPath('geometry.type', 'LineString')->assertJsonMissingPath('key');
});

test('simulated business dates gate a synthetic future route while start audit GPS and arrival timestamps remain real', function (string $businessDate, bool $allowed) {
    $this->travelTo(CarbonImmutable::parse('2026-12-23T08:00:00+05:30'));
    $f = journeyWorkflowFixture();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-28']);
    $f['stock']->forceFill(['week_start_date' => '2026-12-28'])->save();
    finalizeJourneyReceipt($this, $f, 24);
    $this->get(route('driver.routes.index', ['assignment' => $f['journey'], 'week' => 'all']))->assertInertia(fn (Assert $page) => $page->where('selectedRoute.can_start', false)->where('selectedRoute.lock_reason', 'Scheduled for 28 Dec 2026'));
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'business_clock.datetime' => $businessDate.' 08:00:00', 'app.debug' => true]);
    $this->get(route('driver.routes.index', ['assignment' => $f['journey'], 'week' => 'all']))->assertInertia(fn (Assert $page) => $page->where('selectedRoute.can_start', $allowed)->where('businessClock.simulated', true));
    if (! $allowed) {
        $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');

        return;
    }
    $this->get(route('driver.routes.index', ['assignment' => $f['journey'], 'week' => 'current']))->assertInertia(fn (Assert $page) => $page->has('routes', 1));
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $start = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at');
    expect(CarbonImmutable::parse($start)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-23');
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    expect(DB::table('iomdms.audit_logs')->where('action', 'journey.started')->count())->toBe(1);
    $audit = DB::table('iomdms.audit_logs')->where('action', 'journey.started')->first();
    expect(CarbonImmutable::parse($audit->timestamp)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-23');
    $this->postJson(route('driver.routes.arrival', [$f['journey'], $f['stop']]), journeyGps(['captured_at' => '2026-12-28T08:00:00+05:30']))->assertUnprocessable();
    config(['driver_journey.simulate_arrival' => true]);
    $this->post(route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect();
    $this->post(route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect();
    $visit = DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $f['journey'])->first();
    expect($visit->status)->toBe('arrived')->and(CarbonImmutable::parse($visit->arrived_at)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-23');
    $this->assertDatabaseCount('iomdms.location_updates', 0);
    $this->assertDatabaseCount('iomdms.route_stop_visits', 1);
})->with([['2026-12-27', false], ['2026-12-28', true], ['2026-12-29', false]]);
