<?php

use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    routeTestClock('12:00:00');
    config(['manufacturing.stock_handover' => true, 'manufacturing.worker_progress' => true]);
});
afterEach(fn () => CarbonImmutable::setTestNow());

function routeTestClock(string $hour): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 '.$hour, Stock::BUSINESS_TIMEZONE));
}

function visitAction(array $f, string $action, ?string $stop = null): string
{
    return route('driver.stock-route.visit', [$f['journey'], $stop ?? $f['stop'], $action]);
}

function dispatchTo(array $f): string
{
    return route('supervisor.stock-dispatch.store', $f['journey']);
}

function deliverAt(array $f, string $visit): string
{
    return route('driver.stock-route.deliver', [$f['journey'], $visit]);
}

test('arrival and departure are explicit and retries preserve the first timestamps', function (bool $materialized) {
    $f = routeDeliveryFixture();
    $existing = $materialized ? DB::table('iomdms.route_stop_visits')->insertGetId([
        'route_assignment_id' => $f['journey'], 'route_id' => $f['route'], 'route_stop_id' => $f['stop'],
    ], 'visit_id') : null;
    $this->actingAs($f['driver'])->postJson(visitAction($f, 'depart'), ['confirmed' => true])->assertUnprocessable();
    $visit = $this->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertOk()->assertJson(['saved' => true, 'status' => 'arrived'])->json('id');
    if ($existing !== null) {
        expect($visit)->toBe($existing);
    }
    $visits = DB::table('iomdms.route_stop_visits')->where('visit_id', $visit);
    $arrival = $visits->value('arrived_at');
    routeTestClock('12:03:00');
    $this->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertOk()->assertJson(['id' => $visit, 'saved' => false]);
    expect($visits->value('arrived_at'))->toBe($arrival);
    $this->postJson(visitAction($f, 'skip'), ['confirmed' => true, 'reason' => 'An invalid attempt to skip the active stop.'])->assertUnprocessable();
    $this->postJson(visitAction($f, 'depart'), ['confirmed' => true])->assertUnprocessable();
    $reason = ['confirmed' => true, 'reason' => 'The Worker was unavailable when the Driver arrived.'];
    $this->postJson(visitAction($f, 'depart'), $reason)->assertOk()->assertJson(['status' => 'completed']);
    $departure = $visits->value('departed_at');
    routeTestClock('12:04:00');
    $this->postJson(visitAction($f, 'depart'), $reason)->assertOk()->assertJson(['saved' => false]);
    $this->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertUnprocessable();
    expect($visits->value('departed_at'))->toBe($departure);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
})->with([false, true]);

test('only the approved next stop can be arrived at or skipped', function () {
    $f = routeDeliveryFixture();
    $other = workerManufacturingFixture();
    DB::table('iomdms.outside_workers')->where('user_id', $other['worker']->user_id)->update(['zone_id' => $f['zone']]);
    $next = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $f['route'], 'outside_worker_id' => $other['worker']->user_id, 'stop_sequence' => 2], 'stop_id');
    $this->actingAs($f['driver'])->postJson(visitAction($f, 'arrive', $next), ['confirmed' => true])->assertUnprocessable();
    $this->postJson(visitAction($f, 'skip'), ['confirmed' => true, 'reason' => '  '])->assertUnprocessable();
    $skip = ['confirmed' => true, 'reason' => 'The workshop is closed for scheduled electrical maintenance.'];
    $visit = $this->postJson(visitAction($f, 'skip'), $skip)->assertOk()->assertJson(['status' => 'skipped'])->json('id');
    $this->postJson(visitAction($f, 'skip'), $skip)->assertOk()->assertJson(['saved' => false]);
    $this->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertUnprocessable();
    $this->postJson(visitAction($f, 'arrive', $next), ['confirmed' => true])->assertOk();
    $this->assertDatabaseHas('iomdms.route_stop_visits', ['visit_id' => $visit, 'arrived_at' => null, 'departed_at' => null]);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
});

test('invalid active journeys fail closed', function (string $fault) {
    $f = routeDeliveryFixture();
    $a = DB::table('iomdms.route_assignments')->where('assign_id', $f['journey']);
    match ($fault) {
        'past' => $a->update(['schedule_date' => '2026-12-06']),
        'future' => $a->update(['schedule_date' => '2026-12-08']),
        'scheduled' => $a->update(['status' => 'scheduled']),
        'cancelled' => $a->update(['status' => 'cancelled']),
        'finished' => $a->update(['finished_at' => '2026-12-07T09:30:00+05:30']),
        'future start' => $a->update(['started_at' => '2026-12-07T16:00:00+05:30']),
        'unapproved' => DB::table('iomdms.routes')->where('route_id', $f['route'])->update(['status' => 'proposed']),
        'unordered' => DB::table('iomdms.route_stops')->where('stop_id', $f['stop'])->update(['stop_sequence' => null]),
        'wrong vehicle' => $a->update(['vehicle_id' => routeDeliveryFixture()['vehicle']]),
        'conflicting journeys' => DB::table('iomdms.route_assignments')->insert([
            'route_id' => $f['route'], 'delivery_staff_id' => $f['driver']->user_id, 'vehicle_id' => $f['vehicle'],
            'schedule_date' => '2026-12-07', 'status' => 'in_progress', 'started_at' => '2026-12-07T07:00:00+05:30',
        ]),
    };
    $this->actingAs($f['driver'])->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.route_stop_visits', 0);
})->with(['past', 'future', 'scheduled', 'cancelled', 'finished', 'future start', 'unapproved', 'unordered', 'wrong vehicle', 'conflicting journeys']);

test('real dispatch and mixed deliveries gate Worker progress without changing manufacturing data', function (string $status) {
    $f = routeDeliveryFixture();
    $f['stock']->forceFill(['status' => $status])->save();
    [$one, $two, $three] = $f['items'];
    $source = DB::table('iomdms.stock_items')->where('stock_id', $f['stock']->getKey());
    $before = $source->orderBy('item_id')->get()->toJson();
    $percent = fn ($id) => route('worker.weekly-stock.progress', $id);
    $change = ['sections' => 5, 'expected_progress_percent' => 0];
    $this->actingAs($f['worker'])->patchJson($percent($one), $change)->assertUnprocessable();
    $visit = $this->actingAs($f['driver'])->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertOk()->json('id');
    $delivery = deliverAt($f, $visit);
    $this->postJson($delivery, routeTransferPayload($f, [$one => 'transferred']))->assertUnprocessable();
    $payload = routeTransferPayload($f, array_fill_keys($f['items'], 'transferred'));
    routeTestClock('12:01:00');
    $this->actingAs($f['supervisor'])->postJson(dispatchTo($f), $payload)->assertOk()->assertJson(['status' => 'pending', 'saved' => true]);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $payload['submission_id'], 'from_user_id' => $f['supervisor']->user_id]);
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $payload['submission_id'], 'actor_user_id' => $f['supervisor']->user_id, 'action' => 'stock_handover.offered']);
    $this->postJson(dispatchTo($f), $payload)->assertOk()->assertJson(['saved' => false]);
    $this->postJson(dispatchTo($f), array_replace($payload, ['reason' => 'Different evidence']))->assertUnprocessable();
    $this->postJson(dispatchTo($f), routeTransferPayload($f, [$one => 'transferred']))->assertUnprocessable();
    $this->actingAs($f['worker'])->patchJson($percent($one), $change)->assertUnprocessable();
    confirmCustodyOffer($this, $payload['submission_id'], $f['driver'], $f['items']);
    routeTestClock('12:02:00');
    $failed = routeTransferPayload($f, [$three => 'transferred']);
    $this->actingAs($f['driver'])->postJson($delivery, $failed)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $failed['submission_id'], $f['worker'], []);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $failed['submission_id'], 'status' => 'failed']);
    $mixed = routeTransferPayload($f, [$one => 'transferred', $two => 'transferred']);
    $this->actingAs($f['driver'])->postJson($delivery, $mixed)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $mixed['submission_id'], $f['worker'], [$one]);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $mixed['submission_id'], 'status' => 'partial']);
    expect($source->get()->toJson())->toBe($before)->and($f['stock']->fresh()->status->value)->toBe($status);
    $this->actingAs($f['worker'])->patchJson($percent($two), $change)->assertUnprocessable();
    $this->patchJson($percent($three), $change)->assertUnprocessable();
    routeTestClock('12:03:00');
    $this->patchJson($percent($one), $change)->assertOk();
    routeTestClock('12:04:00');
    $this->actingAs($f['driver'])->postJson($delivery, routeTransferPayload($f, [$one => 'transferred']))->assertUnprocessable();
    $retry = routeTransferPayload($f, [$two => 'transferred']);
    $this->postJson($delivery, $retry)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $retry['submission_id'], $f['worker'], [$two]);
    $this->actingAs($f['driver'])->postJson(visitAction($f, 'depart'), ['confirmed' => true])->assertOk();
    $this->postJson($delivery, $mixed)->assertOk()->assertJson(['saved' => false, 'status' => 'partial']);
    $this->postJson($delivery, routeTransferPayload($f, [$three => 'transferred']))->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_handovers', 4);
    $this->assertDatabaseCount('iomdms.stock_handover_items', 7);
    $this->assertDatabaseCount('iomdms.audit_logs', 11);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
})->with(['planned', 'nets_assigned']);

test('partial and missing Driver receipts preserve company custody and allow explicit retries', function () {
    $f = routeDeliveryFixture();
    [$one, $two] = $f['items'];
    $url = dispatchTo($f);
    $this->actingAs($f['supervisor'])->postJson($url, routeTransferPayload($f, [$one => 'not_transferred']))->assertUnprocessable();
    $offer = routeTransferPayload($f, [$one => 'transferred', $two => 'transferred']);
    $this->postJson($url, $offer)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $offer['submission_id'], $f['driver'], [$one]);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $offer['submission_id'], 'status' => 'partial']);
    $missing = routeTransferPayload($f, [$two => 'transferred']);
    $this->actingAs($f['supervisor'])->postJson($url, $missing)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $missing['submission_id'], $f['driver'], []);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $missing['submission_id'], 'status' => 'failed']);
    $retry = routeTransferPayload($f, [$two => 'transferred']);
    $this->actingAs($f['supervisor'])->postJson($url, $retry)->assertOk()->assertJson(['status' => 'pending']);
    confirmCustodyOffer($this, $retry['submission_id'], $f['driver'], [$two]);
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $retry['submission_id'], 'status' => 'completed']);
    $this->assertDatabaseCount('iomdms.audit_logs', 6);
});

test('invalid dispatch payload and manufacturing relationships leave no handovers', function (string $fault) {
    $f = routeDeliveryFixture();
    $other = routeDeliveryFixture();
    $id = $f['items'][0];
    $body = routeTransferPayload($f, [$id => 'transferred']);
    $status = 422;
    switch ($fault) {
        case 'empty': $body['items'] = [];
            break;
        case 'duplicate': $body['items'][] = $body['items'][0];
            break;
        case 'tampered': $body['to_user_id'] = $other['worker']->user_id;
            break;
        case 'cross stock': $body['items'][0]['item_id'] = $other['items'][0];
            $status = 404;
            break;
        case 'worker not on route': $body = routeTransferPayload($other, [$other['items'][0] => 'transferred']);
            $status = 404;
            break;
        case 'cancelled': $f['stock']->forceFill(['status' => 'cancelled'])->save();
            break;
        case 'count mismatch': $f['stock']->forceFill(['planned_quantity' => 4])->save();
            break;
        case 'progress': DB::table('iomdms.stock_items')->where('item_id', $id)->update(['status' => 'in_progress', 'progress_percent' => 60]);
            break;
    }
    $this->actingAs($f['supervisor'])->postJson(dispatchTo($f), $body)->assertStatus($status);
    $this->assertDatabaseCount('iomdms.stock_handovers', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['empty', 'duplicate', 'tampered', 'cross stock', 'worker not on route', 'cancelled', 'count mismatch', 'progress']);

test('write routes check roles, verification, ownership and production exposure', function () {
    $f = routeDeliveryFixture();
    $other = routeDeliveryFixture();
    $body = routeTransferPayload($f, [$f['items'][0] => 'transferred']);
    $this->postJson(dispatchTo($f), $body)->assertUnauthorized();
    foreach ([$f['driver'], $f['worker'], $f['manager'], User::factory()->create(['role' => UserRole::Admin])] as $user) {
        $this->actingAs($user)->postJson(dispatchTo($f), $body)->assertForbidden();
    }
    $former = $this->actingAs($f['manager'])->postJson('/manager/stock-dispatch/'.$f['journey'], $body);
    expect($former->status())->toBeIn([404, 405]);
    $this->actingAs($other['driver'])->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertNotFound();
    $unverified = User::factory()->unverified()->create(['role' => UserRole::Supervisor]);
    $this->actingAs($unverified)->postJson(dispatchTo($f), $body)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => UserRole::Supervisor]))->postJson(dispatchTo($f), $body)->assertForbidden();
    $this->actingAs($f['supervisor']);
    config(['manufacturing.stock_handover' => false]);
    $this->postJson(dispatchTo($f), $body)->assertNotFound();
    config(['manufacturing.stock_handover' => true]);
    app()->instance('env', 'production');
    try {
        $this->withSession(['_token' => 'delivery-test-token'])->withHeader('X-CSRF-TOKEN', 'delivery-test-token')
            ->postJson(dispatchTo($f), $body)->assertNotFound();
    } finally {
        app()->instance('env', 'testing');
    }
});

test('Driver workspace limits history by owner and Manager workspace displays the current assignment', function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $f = routeDeliveryFixture();
    $other = routeDeliveryFixture();
    $previous = DB::table('iomdms.stock_handovers')->insertGetId([
        'protocol_version' => 0,
        'stock_id' => $other['stock']->getKey(), 'route_assignment_id' => $other['journey'], 'from_user_id' => $other['manager']->user_id,
        'to_user_id' => $other['driver']->user_id, 'type' => 'company_to_driver', 'status' => 'completed',
        'handover_date' => '2026-12-07T08:00:00+05:30',
    ], 'handover_id');
    DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $previous, 'stock_item_id' => $other['items'][0], 'outcome' => 'transferred']);
    $this->actingAs($other['driver'])->get(route('driver.stock-route.index', ['assignment' => $f['journey']]))->assertNotFound();
    $this->actingAs($f['manager'])->get(route('manager.stock-dispatch.index', ['assignment' => $f['journey'], 'stock' => $f['stock']->getKey()]))
        ->assertInertia(fn (Assert $p) => $p->component('manager/stock-dispatch')->where('assignment.assign_id', $f['journey'])
            ->where('active', true)->where('enabled', false)->has('items.data', 3)->where('items.data.0.eligible', false));
    $this->get(route('manager.stock-dispatch.index', ['assignment' => $other['journey']]))
        ->assertInertia(fn (Assert $p) => $p->has('assignments', 2)->where('recent.0.handover_id', $previous)
            ->where('outstanding', 1)->where('enabled', false));
    $this->actingAs($f['supervisor'])->get(route('supervisor.stock-dispatch.index', ['assignment' => $f['journey'], 'stock' => $f['stock']->getKey()]))
        ->assertRedirect(route('supervisor.stock-custody.index', ['assignment' => $f['journey'], 'search' => $f['stock']->getKey()]));
    $this->get(route('supervisor.stock-dispatch.index', ['assignment' => $other['journey']]))->assertNotFound();
    $this->get(route('supervisor.stock-dispatch.index', ['assignment' => $f['journey'], 'stock' => $other['stock']->getKey()]))->assertNotFound();
    config(['manufacturing.stock_handover' => false]);
    $this->actingAs($f['driver'])->get(route('driver.stock-route.index'))
        ->assertInertia(fn (Assert $p) => $p->component('driver/stock-route')->where('enabled', true)->where('next', $f['stop']));
});

test('zone scope and eligibility are rechecked for direct dispatch and for authorized replay', function (string $fault) {
    legacyAssignmentConflicts();
    $f = routeDeliveryFixture();
    $elsewhere = routeDeliveryFixture();
    $assignment = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment']);
    $staff = DB::table('iomdms.company_staff')->where('user_id', $f['supervisor']->user_id);
    $payload = routeTransferPayload($f, [$f['items'][0] => 'transferred']);
    $this->actingAs($f['supervisor']);
    $status = $fault === 'inactive account' ? 401 : 403;
    $url = dispatchTo($f);
    switch ($fault) {
        case 'inactive staff': $staff->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
            break;
        case 'inactive account': $f['supervisor']->forceFill(['account_status' => 'deactivated'])->save();
            break;
        case 'missing zone': $assignment->update(assignmentTestCancellation());
            break;
        case 'expired zone': $assignment->update(['effective_to' => '2026-12-06']);
            break;
        case 'conflict': DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $elsewhere['assignment'])->update(['zone_id' => $f['zone']]);
            break;
        case 'cross-zone route': $url = dispatchTo($elsewhere);
            $status = 404;
            break;
        case 'mixed zone':
            DB::table('iomdms.route_stops')->insert(['route_id' => $f['route'], 'outside_worker_id' => $elsewhere['worker']->user_id, 'stop_sequence' => 2]);
            $status = 404;
            break;
        case 'replay after expiry':
            $this->postJson($url, $payload)->assertOk();
            $assignment->update(assignmentTestCancellation());
            break;
    }
    $this->postJson($url, $payload)->assertStatus($status);
    $this->assertDatabaseCount('iomdms.stock_handovers', $fault === 'replay after expiry' ? 1 : 0);
})->with(['inactive staff', 'inactive account', 'missing zone', 'expired zone', 'conflict', 'cross-zone route', 'mixed zone', 'replay after expiry']);

test('Driver delivers valid dispatch evidence recorded by previous company roles or a former zone Supervisor', function (UserRole $role) {
    $f = routeDeliveryFixture();
    $sender = match ($role) {
        UserRole::Manager => $f['manager']->user_id,
        UserRole::Supervisor => $f['supervisor']->user_id,
        default => User::factory()->create(['role' => UserRole::Admin])->user_id,
    };
    $item = $f['items'][0];
    $header = DB::table('iomdms.stock_handovers')->insertGetId([
        'protocol_version' => 0,
        'stock_id' => $f['stock']->getKey(), 'route_assignment_id' => $f['journey'], 'from_user_id' => $sender,
        'to_user_id' => $f['driver']->user_id, 'type' => 'company_to_driver', 'status' => 'completed',
        'handover_date' => '2026-12-07T08:00:00+05:30',
    ], 'handover_id');
    DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $header, 'stock_item_id' => $item, 'outcome' => 'transferred']);
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update(assignmentTestCancellation());
    $visit = $this->actingAs($f['driver'])->postJson(visitAction($f, 'arrive'), ['confirmed' => true])->assertOk()->json('id');
    $this->postJson(deliverAt($f, $visit), routeTransferPayload($f, [$item => 'transferred']))->assertOk();
    $this->assertDatabaseHas('iomdms.stock_handovers', ['handover_id' => $header, 'from_user_id' => $sender]);
})->with([UserRole::Manager, UserRole::Admin, UserRole::Supervisor]);
