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
    $this->workers = new Collection([completedStaffTestUser('outside_worker'), completedStaffTestUser('outside_worker'), completedStaffTestUser('outside_worker')]);
    $this->drivers = new Collection([completedStaffTestUser('delivery_staff'), completedStaffTestUser('delivery_staff')]);
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $this->workers[0]->getKey())->value('zone_id');
    DB::table('iomdms.outside_workers')->whereIn('user_id', $this->workers->modelKeys())->update(['zone_id' => $zone]);
    foreach ($this->drivers as $position => $driver) {
        DB::table('iomdms.delivery_staff')->where('user_id', $driver->getKey())->update(['zone_id' => $zone, 'licence_no' => 'SYNTHETIC-APPROVAL-'.$position]);
    }
    DB::table('iomdms.supervisor_zone_assignments')->insert(['manager_id' => $manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $zone, 'effective_from' => '2026-12-01', 'effective_to' => '2027-12-31', 'status' => 'active']);
    $this->net = NetType::query()->create(['type_name' => 'Synthetic Proposed approval NET', 'unit_mfg_price' => '10.00']);
    $this->actingAs($this->supervisor);
    foreach ($this->workers as $worker) {
        DB::table('iomdms.worker_qualifications')->insert(['outside_worker_id' => $worker->getKey(), 'net_type_id' => $this->net->getKey(), 'weekly_capacity' => 20]);
        $this->postJson(route('supervisor.stock-assignment.store'), ['outside_worker_id' => $worker->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 2, 'expected_week_start_date' => '2026-12-21'])->assertCreated();
    }
    $this->payload = ['route_name' => 'Synthetic route A', 'name_automatic' => false, 'driver_id' => $this->drivers[0]->getKey(), 'schedule_date' => '2026-12-21', 'worker_ids' => [$this->workers[0]->getKey(), $this->workers[1]->getKey()]];
    $this->assignmentId = $this->postJson(route('supervisor.route-assignment.store'), $this->payload)->assertCreated()->json('assignment_id');
    $this->otherAssignment = $this->postJson(route('supervisor.route-assignment.store'), [...$this->payload, 'route_name' => 'Synthetic route B', 'driver_id' => $this->drivers[1]->getKey(), 'worker_ids' => [$this->workers[2]->getKey()]])->assertCreated()->json('assignment_id');
    $this->approvalUrl = route('supervisor.route-assignment.approval', $this->assignmentId);
    $this->assignUrl = route('supervisor.route-assignment.assign-nets', $this->assignmentId);
    $this->approveUrl = route('supervisor.route-assignment.approve', $this->assignmentId);
    $this->context = $this->getJson($this->approvalUrl)->assertOk()->json();
});

function routeApprovalStockInput(array $context, int $index): array
{
    $stock = $context['stocks'][$index];

    return ['confirmed' => true, 'expected' => $context['expected'], 'stock_id' => $stock['stock_id'], 'stock_expected' => [
        'outside_worker_id' => $stock['outside_worker_id'], 'net_type_id' => $stock['net_type_id'], 'week_start_date' => $stock['week_start_date'], 'planned_quantity' => $stock['planned_quantity'],
    ]];
}

test('multiple Proposed routes reserve planned stocks without individual NETs custody or journey activity', function () {
    $this->assertDatabaseCount('iomdms.routes', 2);
    $this->assertDatabaseCount('iomdms.route_stops', 3);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->assertDatabaseCount('iomdms.stock_handovers', 0);
    $this->assertDatabaseCount('iomdms.route_stop_visits', 0);
    expect(DB::table('iomdms.routes')->pluck('status')->all())->toBe(['proposed', 'proposed'])
        ->and(DB::table('iomdms.route_assignments')->pluck('status')->all())->toBe(['scheduled', 'scheduled'])
        ->and($this->context['ready'])->toBeFalse();
    $this->postJson($this->approveUrl, ['confirmed' => true, 'expected' => $this->context['expected']])->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('planned-stock route stops can be reordered while Proposed without touching stocks', function () {
    $edit = $this->getJson(route('supervisor.route-assignment.edit', $this->assignmentId))->assertOk()->json();
    $before = DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toJson();
    $this->patchJson(route('supervisor.route-assignment.update', $this->assignmentId), [...$this->payload, 'worker_ids' => array_reverse($this->payload['worker_ids']), 'expected' => $edit['expected']])->assertOk();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    expect(DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toJson())->toBe($before);
    $this->context['expected']['route'] = '0';
    $this->postJson($this->assignUrl, routeApprovalStockInput($this->context, 0))->assertUnprocessable()->assertJsonValidationErrors('expected');
});

test('NET assignment and final approval affect only this route and make its stock and structure immutable', function () {
    foreach (array_keys($this->context['stocks']) as $index) {
        $this->postJson($this->assignUrl, routeApprovalStockInput($this->context, $index))->assertOk();
    }
    $this->getJson($this->approvalUrl)->assertOk()->assertJson(['ready' => true]);
    $this->postJson($this->approveUrl, ['confirmed' => true, 'expected' => $this->context['expected']])->assertOk();
    $routeId = $this->context['assignment']['route_id'];
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $routeId, 'status' => 'approved']);
    $other = $this->getJson(route('supervisor.route-assignment.approval', $this->otherAssignment))->assertOk()->json();
    expect($other['stocks'][0]['status'])->toBe('planned')->and($other['stocks'][0]['item_count'])->toBe(0)
        ->and(DB::table('iomdms.stock_items')->count())->toBe(4)
        ->and(DB::table('iomdms.stock_items')->distinct()->count('unique_net_no'))->toBe(4)
        ->and(DB::table('iomdms.stock_items')->where('applied_unit_price', '10.00')->count())->toBe(4);
    $this->getJson(route('supervisor.route-assignment.edit', $this->assignmentId))->assertUnprocessable();
    $stock = $this->context['stocks'][0];
    $this->patchJson(route('supervisor.stock-assignment.update', $stock['stock_id']), [
        'outside_worker_id' => $stock['outside_worker_id'], 'net_type_id' => $stock['net_type_id'], 'planned_quantity' => 3,
        'expected_week_start_date' => '2026-12-21', 'expected' => routeApprovalStockInput($this->context, 0)['stock_expected'],
    ])->assertUnprocessable()->assertJsonValidationErrors('stock');
    $this->assertDatabaseCount('iomdms.stock_handovers', 0);
    $this->assertDatabaseCount('iomdms.route_stop_visits', 0);
});

test('partial NET success remains Proposed and duplicate or stale retries cannot create extra NETs', function () {
    $first = routeApprovalStockInput($this->context, 0);
    $second = routeApprovalStockInput($this->context, 1);
    $this->postJson($this->assignUrl, $first)->assertOk();
    $this->postJson($this->assignUrl, $first)->assertUnprocessable();
    DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $second['stock_expected']['outside_worker_id'])->update(['status' => 'disqualified']);
    $this->postJson($this->assignUrl, $second)->assertUnprocessable();
    $this->postJson($this->approveUrl, ['confirmed' => true, 'expected' => $this->context['expected']])->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_items', 2);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $this->context['assignment']['route_id'], 'status' => 'proposed']);
    DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $second['stock_expected']['outside_worker_id'])->update(['status' => 'qualified']);
    $this->postJson($this->assignUrl, $second)->assertOk();
    $this->postJson($this->approveUrl, ['confirmed' => true, 'expected' => $this->context['expected']])->assertOk();
    $this->assertDatabaseCount('iomdms.stock_items', 4);
});

test('a stock from another Proposed route cannot be generated through this approval', function () {
    $other = $this->getJson(route('supervisor.route-assignment.approval', $this->otherAssignment))->assertOk()->json();
    $input = routeApprovalStockInput($other, 0);
    $input['expected'] = $this->context['expected'];
    $this->postJson($this->assignUrl, $input)->assertNotFound();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('other roles or a Supervisor without this zone cannot read or mutate approval', function (string $role) {
    $actor = completedStaffTestUser($role);
    $this->actingAs($actor);
    if ($role === 'supervisor') {
        $this->getJson($this->approvalUrl)->assertNotFound();
    } else {
        $this->getJson($this->approvalUrl)->assertForbidden();
    }
    $this->postJson($this->assignUrl, routeApprovalStockInput($this->context, 0))->assertForbidden();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with(['supervisor', 'admin', 'manager', 'outside_worker', 'delivery_staff']);
