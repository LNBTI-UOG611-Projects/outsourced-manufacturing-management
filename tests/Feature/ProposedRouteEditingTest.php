<?php

use App\Models\NetType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->withoutVite();
    $this->withHeader('X-IOMDMS-Planning', 'guided');
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Asia/Colombo'));
    $this->supervisor = completedStaffTestUser('supervisor');
    $manager = completedStaffTestUser('manager');
    $this->driver = completedStaffTestUser('delivery_staff');
    $this->workers = new Collection([completedStaffTestUser('outside_worker'), completedStaffTestUser('outside_worker'), completedStaffTestUser('outside_worker')]);
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $this->workers->first()->getKey())->value('zone_id');
    DB::table('iomdms.outside_workers')->whereIn('user_id', $this->workers->modelKeys())->update(['zone_id' => $zone]);
    DB::table('iomdms.delivery_staff')->where('user_id', $this->driver->getKey())->update(['zone_id' => $zone, 'licence_no' => 'SYNTHETIC-EDIT-LICENCE']);
    DB::table('iomdms.supervisor_zone_assignments')->insert(['manager_id' => $manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $zone, 'effective_from' => '2026-12-01', 'effective_to' => '2027-12-31', 'status' => 'active']);
    $net = NetType::query()->create(['type_name' => 'Synthetic editable route NET', 'unit_mfg_price' => '10.00']);
    $this->actingAs($this->supervisor);
    foreach ($this->workers as $worker) {
        DB::table('iomdms.worker_qualifications')->insert(['outside_worker_id' => $worker->getKey(), 'net_type_id' => $net->getKey(), 'weekly_capacity' => 20]);
        $stock = $this->postJson(route('supervisor.stock-assignment.store'), ['outside_worker_id' => $worker->getKey(), 'net_type_id' => $net->getKey(), 'planned_quantity' => 2, 'expected_week_start_date' => '2026-12-21'])->assertCreated()->json('stock_id');
        $this->postJson(route('supervisor.stock-assignment.assign', $stock), ['confirmed' => true, 'expected' => ['outside_worker_id' => $worker->getKey(), 'net_type_id' => $net->getKey(), 'week_start_date' => '2026-12-21', 'planned_quantity' => 2]])->assertOk();
    }
    $this->payload = ['route_name' => 'Editable synthetic route', 'name_automatic' => false, 'driver_id' => $this->driver->getKey(), 'schedule_date' => '2026-12-21', 'worker_ids' => $this->workers->take(2)->modelKeys()];
    $this->assignmentId = $this->postJson(route('supervisor.route-assignment.store'), $this->payload)->assertCreated()->json('assignment_id');
    $this->routeId = DB::table('iomdms.route_assignments')->where('assign_id', $this->assignmentId)->value('route_id');
    $this->saveUrl = route('supervisor.route-assignment.update', $this->assignmentId);
    $this->payload['expected'] = $this->getJson(route('supervisor.route-assignment.edit', $this->assignmentId))->assertOk()->json('expected');
    $this->itemsBefore = DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson();
    $this->stocksBefore = DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toJson();
});

test('a proposed route can add remove and reorder stops without replacing retained UUIDs or modifying NETs', function () {
    $retained = DB::table('iomdms.route_stops')->where('route_id', $this->routeId)->where('outside_worker_id', $this->workers[0]->getKey())->value('stop_id');
    $this->payload['worker_ids'] = [$this->workers[2]->getKey(), $this->workers[0]->getKey()];
    $this->patchJson($this->saveUrl, $this->payload)->assertOk()->assertJson(['assignment_id' => $this->assignmentId]);
    $rows = DB::table('iomdms.route_stops')->where('route_id', $this->routeId)->orderBy('stop_sequence')->get();
    expect($rows->pluck('outside_worker_id')->all())->toBe($this->payload['worker_ids'])
        ->and($rows[1]->stop_id)->toBe($retained)
        ->and(DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson())->toBe($this->itemsBefore)
        ->and(DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toJson())->toBe($this->stocksBefore);
    $this->assertDatabaseCount('iomdms.route_assignments', 1);
});

test('duplicate Workers and stale versions reject the whole route edit', function () {
    $before = DB::table('iomdms.route_stops')->where('route_id', $this->routeId)->orderBy('stop_sequence')->get()->toJson();
    $this->patchJson($this->saveUrl, [...$this->payload, 'worker_ids' => [$this->workers[0]->getKey(), $this->workers[0]->getKey()]])->assertUnprocessable();
    $this->payload['expected']['route'] = '0';
    $this->patchJson($this->saveUrl, $this->payload)->assertUnprocessable()->assertJsonValidationErrors('expected');
    expect(DB::table('iomdms.route_stops')->where('route_id', $this->routeId)->orderBy('stop_sequence')->get()->toJson())->toBe($before);
});

test('approved routes and started completed or cancelled assignments reject editing', function (string $routeStatus, string $journeyStatus) {
    DB::table('iomdms.routes')->where('route_id', $this->routeId)->update(['status' => $routeStatus]);
    DB::table('iomdms.route_assignments')->where('assign_id', $this->assignmentId)->update(['status' => $journeyStatus, 'started_at' => in_array($journeyStatus, ['in_progress', 'completed'], true) ? now() : null, 'finished_at' => $journeyStatus === 'completed' ? now() : null]);
    $this->patchJson($this->saveUrl, $this->payload)->assertUnprocessable();
})->with([['approved', 'scheduled'], ['proposed', 'in_progress'], ['proposed', 'completed'], ['proposed', 'cancelled']]);

test('existing custody blocks editing and remains intact', function () {
    $stock = DB::table('iomdms.stocks')->where('outside_worker_id', $this->workers[0]->getKey())->value('stock_id');
    DB::table('iomdms.stock_handovers')->insert(['stock_id' => $stock, 'route_assignment_id' => $this->assignmentId, 'type' => 'company_to_driver', 'from_user_id' => $this->supervisor->getKey(), 'to_user_id' => $this->driver->getKey(), 'status' => 'pending', 'handover_date' => now(), 'offered_at' => now()]);
    $this->patchJson($this->saveUrl, $this->payload)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_handovers', 1);
});

test('disqualified Workers and unavailable vehicles reject editing', function (string $cause) {
    if ($cause === 'qualification') {
        DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $this->workers[0]->getKey())->update(['status' => 'disqualified']);
    } else {
        DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $this->driver->getKey())->update(['status' => 'unavailable']);
    }
    $this->patchJson($this->saveUrl, $this->payload)->assertUnprocessable();
})->with(['qualification', 'vehicle']);

test('other roles and an unassigned Supervisor cannot edit the route', function (string $role) {
    $this->actingAs(completedStaffTestUser($role))->patchJson($this->saveUrl, $this->payload)->assertForbidden();
})->with(['supervisor', 'manager', 'outside_worker', 'delivery_staff']);
