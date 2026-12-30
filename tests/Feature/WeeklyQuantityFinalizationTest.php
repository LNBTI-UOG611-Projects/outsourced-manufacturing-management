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
    $this->workers = new Collection([completedStaffTestUser('outside_worker'), completedStaffTestUser('outside_worker')]);
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $this->workers[0]->getKey())->value('zone_id');
    DB::table('iomdms.outside_workers')->whereIn('user_id', $this->workers->modelKeys())->update(['zone_id' => $zone]);
    DB::table('iomdms.supervisor_zone_assignments')->insert(['manager_id' => $manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $zone, 'effective_from' => '2026-12-01', 'effective_to' => '2027-12-31', 'status' => 'active']);
    $this->net = NetType::query()->create(['type_name' => 'Synthetic batch quantity NET', 'unit_mfg_price' => '10.00']);
    foreach ($this->workers as $worker) {
        DB::table('iomdms.worker_qualifications')->insert(['outside_worker_id' => $worker->getKey(), 'net_type_id' => $this->net->getKey(), 'weekly_capacity' => 20]);
    }
    $this->actingAs($this->supervisor);
    $this->url = route('supervisor.stock-assignment.finalize-quantities');
    $this->payload = ['confirmed' => true, 'expected_week_start_date' => '2026-12-21', 'workers' => $this->workers->map(fn ($worker): array => ['outside_worker_id' => $worker->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 10, 'stock_id' => null])->all()];
});

test('finalization saves every Worker plan and audit together without generating NETs', function () {
    $this->postJson($this->url, $this->payload)->assertOk()->assertJsonCount(2, 'stock_ids');
    $this->assertDatabaseCount('iomdms.stocks', 2);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->assertDatabaseCount('iomdms.stock_handovers', 0);
    expect(DB::table('iomdms.audit_logs')->where('action', 'stock.planned')->count())->toBe(2);
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stocks', 2);
    expect(DB::table('iomdms.audit_logs')->where('action', 'stock.planned')->count())->toBe(2);
});

test('a later invalid quantity rolls back all preceding plans and audits', function () {
    $this->payload['workers'][1]['planned_quantity'] = 21;
    $before = DB::table('iomdms.audit_logs')->count();
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stocks', 0);
    expect(DB::table('iomdms.audit_logs')->count())->toBe($before);
});

test('finalization requires every eligible Worker and explicit confirmation', function (string $change) {
    if ($change === 'missing') {
        array_pop($this->payload['workers']);
    } elseif ($change === 'duplicate') {
        $this->payload['workers'][1] = $this->payload['workers'][0];
    } elseif ($change === 'week') {
        $this->payload['expected_week_start_date'] = '2026-12-28';
    } else {
        $this->payload['confirmed'] = false;
    }
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with(['missing', 'duplicate', 'week', 'confirmation']);

test('finalization rejects other roles and a Supervisor without this zone', function (string $role) {
    $this->actingAs(completedStaffTestUser($role))->postJson($this->url, $this->payload)->assertForbidden();
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with(['supervisor', 'manager', 'outside_worker', 'delivery_staff']);

test('a stale existing plan prevents every quantity change in the batch', function () {
    $this->postJson($this->url, $this->payload)->assertOk();
    foreach ($this->payload['workers'] as &$entry) {
        $stock = DB::table('iomdms.stocks')->where('outside_worker_id', $entry['outside_worker_id'])->first();
        $entry['stock_id'] = $stock->stock_id;
        $entry['expected'] = ['outside_worker_id' => $entry['outside_worker_id'], 'net_type_id' => $entry['net_type_id'], 'planned_quantity' => 10, 'week_start_date' => '2026-12-21'];
        $entry['planned_quantity'] = 12;
    }
    unset($entry);
    $this->payload['workers'][1]['expected']['planned_quantity'] = 9;
    $before = DB::table('iomdms.audit_logs')->count();
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    expect(DB::table('iomdms.stocks')->pluck('planned_quantity')->map(intval(...))->all())->toBe([10, 10])
        ->and(DB::table('iomdms.audit_logs')->count())->toBe($before);
});
