<?php

use App\Distribution\DriverJourneys;
use App\Distribution\JourneyProgress;
use App\Distribution\OpenRouteServiceDirections;
use App\Distribution\SupervisorRoutePlanning;
use App\Distribution\SupervisorStockCustody;
use App\Manufacturing\WorkerItemCustody;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00+05:30'));
    config(['onboarding.profile_photo_required' => false, 'driver_journey.simulate_arrival' => true]);
});
afterEach(fn () => $this->travelBack());

function completionFixture(): array
{
    $f = routeDeliveryFixture(25);
    DB::table('iomdms.zones')->where('zone_id', $f['zone'])->update(['delivery_day' => 1]);
    $f['stock']->forceFill(['status' => 'nets_assigned', 'net_type_id' => $f['net']->getKey()])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'scheduled', 'started_at' => null]);

    return $f;
}
function completionCompany($test, array $root, array $target, int $received = 25): void
{
    $id = (string) Str::uuid();
    $test->actingAs($root['supervisor'])->post(route('supervisor.stock-custody.issue', [$root['journey'], $target['stock']->getKey()]), ['confirmed' => true, 'submission_id' => $id, 'item_ids' => $target['items']])->assertRedirect()->assertSessionHasNoErrors();
    confirmCustodyOffer($test, $id, $root['driver'], array_slice($target['items'], 0, $received));
}
function completionOffer($test, array $root, array $target, string $visit, int $quantity = 25): string
{
    $payload = routeTransferPayload($target, array_fill_keys(array_slice($target['items'], 0, $quantity), 'transferred'));
    $test->actingAs($root['driver'])->postJson(route('driver.stock-route.deliver', [$root['journey'], $visit]), $payload)->assertOk()->assertJson(['status' => 'pending']);

    return $payload['submission_id'];
}
function completionArrival($test, array $root, array $target): string
{
    $test->actingAs($root['driver'])->post(route('driver.routes.simulate-arrival', [$root['journey'], $target['stop']]), ['confirmed' => true])->assertRedirect(route('driver.stock-route.index', ['assignment' => $root['journey'], 'week' => 'all', 'stock' => $target['stock']->getKey()]));

    return DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $root['journey'])->where('route_stop_id', $target['stop'])->value('visit_id');
}

test('completion rejects missing arrival pending verification partial Worker receipt and other Drivers', function () {
    $f = completionFixture();
    completionCompany($this, $f, $f);
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    $url = route('driver.routes.complete-stop', [$f['journey'], $f['stop']]);
    $this->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->travel(1)->seconds();
    $visit = completionArrival($this, $f, $f);
    $this->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
    $other = completionFixture();
    $this->actingAs($other['driver'])->post($url, ['confirmed' => true])->assertNotFound();
    $this->actingAs($f['worker'])->post($url, ['confirmed' => true])->assertForbidden();
    $this->actingAs($f['driver'])->post($url, [])->assertSessionHasErrors('confirmed');
    $this->travel(1)->seconds();
    $offer = completionOffer($this, $f, $f, $visit);
    $this->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
    confirmCustodyOffer($this, $offer, $f['worker'], array_slice($f['items'], 0, 24));
    $this->actingAs($f['driver'])->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
    // A manipulated legacy departure with a reason must not bypass the same rule.
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'depart']), ['confirmed' => true, 'reason' => 'Trying the previous endpoint'])->assertUnprocessable();
    $this->assertDatabaseHas('iomdms.route_stop_visits', ['visit_id' => $visit, 'status' => 'arrived', 'departed_at' => null]);
    expect(DB::table('iomdms.audit_logs')->where('action', 'route_stop_completed')->count())->toBe(0);
});

test('three sequential completions advance map destinations preserve custody and leave the journey in progress', function () {
    $f = completionFixture();
    $second = completionFixture();
    $third = completionFixture();
    foreach ([$second, $third] as $index => &$target) {
        DB::table('iomdms.outside_workers')->where('user_id', $target['worker']->getKey())->update(['zone_id' => $f['zone'], 'latitude' => 7.16 + $index * .01, 'longitude' => 80.06 + $index * .01]);
        $target['stop'] = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $target['worker']->getKey(), 'stop_sequence' => $index + 2], 'stop_id');
        if ($index === 0) {
            $second = $target;
        } else {
            $third = $target;
        }
    }
    unset($target);
    completionCompany($this, $f, $f);
    completionCompany($this, $f, $second);
    completionCompany($this, $f, $third, 24);
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $started = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('started_at');
    $this->post(route('driver.routes.complete-stop', [$f['journey'], $second['stop']]), ['confirmed' => true])->assertSessionHasErrors('operation');
    foreach ([$f, $second, $third] as $index => $target) {
        $this->travel(1)->seconds();
        $visit = completionArrival($this, $f, $target);
        $arrived = DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->value('arrived_at');
        $quantity = $index === 2 ? 24 : 25;
        $this->travel(1)->seconds();
        $offer = completionOffer($this, $f, $target, $visit, $quantity);
        confirmCustodyOffer($this, $offer, $target['worker'], array_slice($target['items'], 0, $quantity));
        $beforeItems = DB::table('iomdms.stock_items')->where('stock_id', $target['stock']->getKey())->orderBy('item_id')->get();
        $beforeHandovers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $f['journey'])->orderBy('handover_id')->get();
        $this->travel(1)->seconds();
        $expected = CarbonImmutable::now();
        $url = route('driver.routes.complete-stop', [$f['journey'], $target['stop']]);
        $this->actingAs($f['driver'])->post($url, ['confirmed' => true])->assertRedirect(route('driver.routes.map', ['assignment' => $f['journey'], 'week' => 'all']))->assertSessionHasNoErrors();
        $row = DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->first();
        expect($row->status)->toBe('completed')->and($row->arrived_at)->toBe($arrived)
            ->and(CarbonImmutable::parse($row->departed_at)->equalTo($expected))->toBeTrue()
            ->and(DB::table('iomdms.stock_items')->where('stock_id', $target['stock']->getKey())->orderBy('item_id')->get())->toEqual($beforeItems)
            ->and(DB::table('iomdms.stock_handovers')->where('route_assignment_id', $f['journey'])->orderBy('handover_id')->get())->toEqual($beforeHandovers);
        $this->travel(1)->seconds();
        $this->post($url, ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        expect(DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->value('departed_at'))->toBe($row->departed_at)
            ->and(DB::table('iomdms.audit_logs')->where('entity_id', $visit)->where('action', 'route_stop_completed')->count())->toBe(1);
        $next = [$second['stop'], $third['stop'], null][$index];
        $this->get(route('driver.routes.map', $f['journey']))->assertOk()->assertInertia(fn (Assert $p) => $p->where('selectedRoute.current_stop', $next)->where('selectedRoute.completed_stops', $index + 1)->where('selectedRoute.status', 'in_progress'));
        $progress = JourneyProgress::forAssignments([$f['journey']])[$f['journey']];
        expect($progress['completed'])->toBe($index + 1)->and($progress['total'])->toBe(3);
        $points = app(DriverJourneys::class)->directionPoints(custodySessionRequest($f['driver']->getKey()), $f['journey']);
        if ($index === 0) {
            expect($points)->toBe([['latitude' => 7.15, 'longitude' => 80.05], ['latitude' => 7.16, 'longitude' => 80.06]]);
            $this->post(route('driver.routes.simulate-arrival', [$f['journey'], $third['stop']]), ['confirmed' => true])->assertConflict();
        } elseif ($index === 1) {
            expect($points)->toBe([['latitude' => 7.16, 'longitude' => 80.06], ['latitude' => 7.17, 'longitude' => 80.07]]);
        } else {
            expect($points)->toBe([]);
            $this->mock(OpenRouteServiceDirections::class, fn ($mock) => $mock->shouldReceive('preview')->never());
            $this->getJson(route('driver.routes.directions', $f['journey']))->assertOk()->assertJson(['complete' => true, 'geometry' => null]);
        }
    }
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'started_at' => $started, 'finished_at' => null]);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $f['route'], 'status' => 'approved']);
    expect(DB::table('iomdms.location_updates')->count())->toBe(0);
    $thirdItems = DB::table('iomdms.stock_items')->where('stock_id', $third['stock']->getKey())->get();
    foreach ($thirdItems as $item) {
        $item->outside_worker_id = $third['worker']->getKey();
    }
    $evidence = app(WorkerItemCustody::class)->evidence($thirdItems);
    expect(collect($evidence)->where('holderKind', 'worker')->count())->toBe(24)
        ->and(collect($evidence)->filter(fn ($state) => $state['holderKind'] === null)->count())->toBe(1);
    // Finishing is explicit and must not change any delivery evidence.
    $beforeItems = DB::table('iomdms.stock_items')->orderBy('item_id')->get();
    $beforeHandovers = DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get();
    $beforeVisits = DB::table('iomdms.route_stop_visits')->orderBy('visit_id')->get();
    $this->travel(1)->seconds();
    $finishTime = CarbonImmutable::now();
    $this->actingAs($f['driver'])->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $finished = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first();
    expect($finished->status)->toBe('completed')->and($finished->started_at)->toBe($started)
        ->and(CarbonImmutable::parse($finished->finished_at)->equalTo($finishTime))->toBeTrue()
        ->and(DB::table('iomdms.stock_items')->orderBy('item_id')->get())->toEqual($beforeItems)
        ->and(DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get())->toEqual($beforeHandovers)
        ->and(DB::table('iomdms.route_stop_visits')->orderBy('visit_id')->get())->toEqual($beforeVisits);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $f['route'], 'status' => 'approved']);
    $this->travel(1)->seconds();
    $this->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    expect(DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->first())->toEqual($finished)
        ->and(DB::table('iomdms.audit_logs')->where('entity_id', $f['journey'])->where('action', 'journey.finished')->count())->toBe(1);
    $this->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->post(route('driver.routes.simulate-arrival', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->get(route('driver.routes.map', $f['journey']))->assertOk()->assertInertia(fn (Assert $p) => $p->where('selectedRoute.status', 'completed')->where('selectedRoute.completed_stops', 3)->where('selectedRoute.can_start', false)->where('selectedRoute.finished_at', $finished->finished_at));
    $this->actingAs($f['supervisor'])->get(route('supervisor.route-assignment.index', ['week' => 'all']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('assignments.data.0.status', 'completed')->where('assignments.data.0.route_status', 'approved')->where('assignments.data.0.journey_progress.completed', 3)->where('assignments.data.0.journey_progress.total', 3));
    $this->getJson(route('supervisor.route-assignment.show', $f['journey']))->assertOk()
        ->assertJsonPath('assignment.status', 'completed')->assertJsonCount(3, 'workers')
        ->assertJsonPath('workers.0.visit_status', 'completed')->assertJsonPath('workers.0.delivery.counts.worker', 25)
        ->assertJsonPath('workers.2.delivery.counts.worker', 24)->assertJsonPath('workers.2.delivery.counts.company', 1)
        ->assertJsonPath('workers.2.delivery.receipts.0.not_received', 1);

});

test('simulated completion preserves real event timestamps and verified custody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23T08:00:00+05:30'));
    $f = completionFixture();
    $f['stock']->forceFill(['week_start_date' => '2026-12-28'])->save();
    DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['schedule_date' => '2026-12-28']);
    config(['business_clock.read_private_file' => false, 'business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'business_clock.datetime' => '2026-12-28 08:00:00', 'app.debug' => true]);
    completionCompany($this, $f, $f);
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->travel(1)->seconds();
    $visit = completionArrival($this, $f, $f);
    $this->travel(1)->seconds();
    $offer = completionOffer($this, $f, $f, $visit);
    confirmCustodyOffer($this, $offer, $f['worker'], $f['items']);
    $this->travel(1)->seconds();
    $this->actingAs($f['driver'])->post(route('driver.routes.complete-stop', [$f['journey'], $f['stop']]), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $departed = DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->value('departed_at');
    expect(CarbonImmutable::parse($departed)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-23')
        ->and(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('with_worker');
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
    $this->actingAs($f['driver'])->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $finished = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->value('finished_at');
    expect(CarbonImmutable::parse($finished)->setTimezone('Asia/Colombo')->toDateString())->toBe('2026-12-23');
    config(['business_clock.datetime' => '2026-12-29 08:00:00']);
    expect(app(WorkerItemCustody::class)->states($f['worker']->getKey(), $f['stock']->getKey(), $f['items']))->each->toBe('with_worker');
});

test('skipping a preceding stop cannot bypass completion for a new pre-journey delivery', function () {
    $f = completionFixture();
    $second = completionFixture();
    DB::table('iomdms.outside_workers')->where('user_id', $second['worker']->getKey())->update(['zone_id' => $f['zone']]);
    $second['stop'] = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $second['worker']->getKey(), 'stop_sequence' => 2], 'stop_id');
    completionCompany($this, $f, $f);
    completionCompany($this, $f, $second);
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'skip']), ['confirmed' => true, 'reason' => 'Attempting to move past an undelivered stop'])->assertOk();
    $this->post(route('driver.routes.simulate-arrival', [$f['journey'], $second['stop']]), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->post(route('driver.routes.complete-stop', [$f['journey'], $second['stop']]), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->assertDatabaseMissing('iomdms.route_stop_visits', ['route_assignment_id' => $f['journey'], 'route_stop_id' => $second['stop']]);
});

// Independent finish checks must reject manipulated stop state as well as normal UI requests.
function finishFixture($test, ?int $workerReceived = 25): array
{
    $f = completionFixture();
    completionCompany($test, $f, $f);
    $test->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    $test->travel(1)->seconds();
    $visit = completionArrival($test, $f, $f);
    $test->travel(1)->seconds();
    $offer = completionOffer($test, $f, $f, $visit);
    if ($workerReceived !== null) {
        confirmCustodyOffer($test, $offer, $f['worker'], array_slice($f['items'], 0, $workerReceived));
    }
    $test->travel(1)->seconds();
    DB::table('iomdms.route_stop_visits')->where('visit_id', $visit)->update(['status' => 'completed', 'departed_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);

    return $f + ['visit' => $visit];
}

test('finish rejects pending arrived and skipped delivery stops', function (string $status) {
    $f = completionFixture();
    completionCompany($this, $f, $f);
    $this->actingAs($f['driver'])->post(route('driver.routes.start', $f['journey']), ['confirmed' => true])->assertRedirect();
    if ($status === 'arrived') {
        completionArrival($this, $f, $f);
    }
    if ($status === 'skipped') {
        $this->postJson(route('driver.stock-route.visit', [$f['journey'], $f['stop'], 'skip']), ['confirmed' => true, 'reason' => 'Synthetic skip case'])->assertOk();
    }
    $this->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
})->with(['pending', 'arrived', 'skipped']);

test('finish independently rejects pending Worker verification and Driver-held NETs', function (?int $received) {
    $f = finishFixture($this, $received);
    $this->actingAs($f['driver'])->post(route('driver.routes.finish', $f['journey']), ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
})->with(['pending Worker offer' => [null], 'partial Worker receipt retains one NET' => [24]]);

test('finish requires confirmation ownership and no conflicting active journey', function () {
    $f = finishFixture($this);
    $other = completionFixture();
    $url = route('driver.routes.finish', $f['journey']);
    $this->actingAs($other['driver'])->post($url, ['confirmed' => true])->assertNotFound();
    $this->actingAs($f['worker'])->post($url, ['confirmed' => true])->assertForbidden();
    $this->actingAs($f['driver'])->post($url, [])->assertSessionHasErrors('confirmed');
    DB::table('iomdms.route_assignments')->where('assign_id', $other['journey'])->update(['delivery_staff_id' => $f['driver']->getKey(), 'status' => 'in_progress', 'started_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);
    $this->post($url, ['confirmed' => true])->assertSessionHasErrors('operation');
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $f['journey'], 'status' => 'in_progress', 'finished_at' => null]);
});

test('Supervisor history and stop preview show exact full and partial Worker receipts without changing evidence', function (int $received) {
    $f = finishFixture($this, $received);
    $before = DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get();
    $beforeLines = DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get();
    $read = new ReflectionMethod(SupervisorStockCustody::class, 'readDetails');
    $detail = $read->invoke(app(SupervisorStockCustody::class), custodySessionRequest($f['supervisor']->getKey()), $f['journey'], $f['stock']->getKey());
    $history = $detail['history'];
    expect($history)->toHaveCount(2)->and($history[0]['type'])->toBe('company_to_driver')->and($history[0]['received'])->toBe(25)
        ->and($history[1]['type'])->toBe('driver_to_worker')->and($history[1]['received'])->toBe($received)
        ->and($history[1]['not_received'])->toBe(25 - $received)->and($history[1]['offered_numbers'])->toHaveCount(25)
        ->and($history[1]['verified_by'])->toBe($f['worker']->name)->and($history[1]['sender_name'])->toBe($f['driver']->name)
        ->and($detail['stock']['custody_counts']['worker'])->toBe($received)->and($detail['stock']['custody_counts']['driver'])->toBe(25 - $received);
    if ($received === 24) {
        expect($history[1]['not_received_numbers'])->toBe([DB::table('iomdms.stock_items')->where('item_id', $f['items'][24])->value('unique_net_no')]);
    }
    $preview = app(SupervisorRoutePlanning::class)->show(custodySessionRequest($f['supervisor']->getKey()), $f['journey']);
    expect($preview['workers'][0]->delivery['counts']['worker'])->toBe($received)
        ->and($preview['workers'][0]->delivery['counts']['driver'])->toBe(25 - $received)
        ->and($preview['workers'][0]->arrived_at)->not->toBeNull()->and($preview['workers'][0]->departed_at)->not->toBeNull()
        ->and(DB::table('iomdms.stock_handovers')->orderBy('handover_id')->get())->toEqual($before)
        ->and(DB::table('iomdms.stock_handover_items')->orderBy('handover_id')->orderBy('stock_item_id')->get())->toEqual($beforeLines);
    $other = completionFixture();
    $this->actingAs($other['supervisor'])->getJson(route('supervisor.route-assignment.show', $f['journey']))->assertNotFound();
    $this->actingAs($f['driver'])->getJson(route('supervisor.stock-custody.details', [$f['journey'], $f['stock']->getKey()]))->assertForbidden();
    try {
        $read->invoke(app(SupervisorStockCustody::class), custodySessionRequest($other['supervisor']->getKey()), $f['journey'], $f['stock']->getKey());
        $this->fail('Other-zone Supervisor could read custody history.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(404);
    }
})->with([25, 24]);
