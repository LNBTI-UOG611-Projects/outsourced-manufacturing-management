<?php

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/WorkerManufacturingFixtures.php';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', Stock::BUSINESS_TIMEZONE));
    config(['manufacturing.worker_progress' => true]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function workerSubmit(string $item, int $sections, int $expected = 0): array
{
    return [route('worker.weekly-stock.progress', $item), ['sections' => $sections, 'expected_progress_percent' => $expected]];
}

function workerItem(string $id): object
{
    return DB::table('iomdms.stock_items')->where('item_id', $id)->first();
}

describe('SCRUM-32 assignments', function () {
    beforeEach(fn () => DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));

    test('assigned typed stock remains visible on non Monday delivery weeks', function () {
        $this->withoutVite();
        $worker = completedStaffTestUser('outside_worker');
        $zone = DB::table('iomdms.outside_workers')->where('user_id', $worker->getKey())->value('zone_id');
        DB::table('iomdms.zones')->where('zone_id', $zone)->update(['delivery_day' => 2]);
        $net = NetType::query()->create(['type_name' => 'Delivery Week Type', 'unit_mfg_price' => '10.00']);
        $serial = 0;
        foreach ([5] as $quantity) {
            $stock = new Stock;
            $stock->forceFill(['outside_worker_id' => $worker->getKey(), 'net_type_id' => $net->getKey(), 'week_start_date' => '2026-12-08', 'planned_quantity' => $quantity, 'status' => StockStatus::NetsAssigned])->saveOrFail();
            for ($i = 0; $i < $quantity; $i++) {
                DB::table('iomdms.stock_items')->insert(['stock_id' => $stock->getKey(), 'net_type_id' => $net->getKey(), 'unique_net_no' => 'DELIVERY-TEST-'.(++$serial), 'applied_unit_price' => '10.00']);
            }
        }
        $this->actingAs($worker);
        $this->get(route('worker.weekly-stock.index', ['week' => '2026-12-08']))->assertOk()->assertInertia(fn (Assert $p) => $p->where('assigned', 5)->where('items.total', 5));
    });

    test('lists owned items by Colombo week, shows historical types and omits empty and cancelled headers', function () {
        $fixture = workerManufacturingFixture();
        $outsider = workerManufacturingFixture();
        $history = workerManufacturingHeader($fixture, '2026-11-30');
        $future = workerManufacturingHeader($fixture, '2026-12-14');
        workerManufacturingHeader($fixture, '2026-12-21', false);
        workerManufacturingHeader($fixture, '2026-12-28')->forceFill(['status' => 'cancelled'])->save();
        DB::table('iomdms.net_types')->where('net_type_id', $fixture['net']->getKey())->update(['status' => 'discontinued']);
        DB::table('iomdms.stock_items')->where('stock_id', $history->getKey())->update([
            'status' => 'verified', 'progress_percent' => 100, 'completed_at' => '2026-12-01 09:00+05:30',
            'verified_at' => '2026-12-02 09:00+05:30', 'verified_by' => $fixture['supervisor']->user_id,
        ]);
        $this->actingAs($fixture['worker']);
        $this->get(route('worker.weekly-stock.index', ['worker_id' => $outsider['worker']->user_id]))
            ->assertInertia(fn (Assert $p) => $p->component('worker/weekly-stock')->where('week', '2026-12-07')
                ->where('weekEnd', '2026-12-13')->where('assigned', 2)->where('completed', 0)
                ->has('items.data', 2)->where('items.data.0.custody', 'awaiting_delivery')->where('items.data.0.can_update', false)
                ->where('items.data', fn ($rows) => $rows->pluck('item_id')->sort()->values()->all() === collect($fixture['items'])->sort()->values()->all()));
        $this->get(route('worker.weekly-stock.index', ['week' => '2026-11-30', 'status' => 'verified']))
            ->assertInertia(fn (Assert $p) => $p->where('completed', 1)->where('items.data.0.type_name', $fixture['net']->type_name)
                ->where('items.data.0.status', 'verified')->where('items.data.0.can_update', false));
        $this->get(route('worker.weekly-stock.index', ['week' => '2026-12-14']))
            ->assertInertia(fn (Assert $p) => $p->where('assigned', 1)->where('items.data.0.unique_net_no', $future->items()->first()->unique_net_no));
        foreach (['2026-12-21', '2026-12-28'] as $week) {
            $this->get(route('worker.weekly-stock.index', ['week' => $week]))
                ->assertInertia(fn (Assert $p) => $p->where('assigned', 0)->where('items', null));
        }
    });

    test('paginates and filters worker items while preserving header totals', function () {
        $fixture = workerManufacturingFixture(22);
        $needle = workerItem($fixture['items'][0])->unique_net_no;
        $this->actingAs($fixture['worker']);
        $this->get(route('worker.weekly-stock.index'))
            ->assertInertia(fn (Assert $p) => $p->where('assigned', 22)->where('items.last_page', 2)->has('items.data', 20));
        $this->get(route('worker.weekly-stock.index', ['page' => 2]))
            ->assertInertia(fn (Assert $p) => $p->where('items.current_page', 2)->has('items.data', 2));
        $this->get(route('worker.weekly-stock.index', ['search' => strtoupper($needle), 'status' => 'planned']))
            ->assertInertia(fn (Assert $p) => $p->where('assigned', 22)->has('items.data', 1)->where('items.data.0.unique_net_no', $needle));
        $this->get(route('worker.weekly-stock.index', ['search' => '%']))
            ->assertInertia(fn (Assert $p) => $p->has('items.data', 0));
        $this->get(route('worker.weekly-stock.index', ['week' => '2026-12-08']))->assertNotFound();
    });

    test('shows only transferred items as actionable when the flag is on', function () {
        $fixture = workerManufacturingFixture();
        workerManufacturingDelivery($fixture, [$fixture['items'][0] => 'transferred', $fixture['items'][1] => 'not_transferred'], ['status' => 'partial']);
        $url = route('worker.weekly-stock.index');
        $this->actingAs($fixture['worker'])->get($url)->assertInertia(fn (Assert $p) => $p->where('items.data', fn ($rows) => $rows->firstWhere('item_id', $fixture['items'][0])['can_update'] === true
            && $rows->firstWhere('item_id', $fixture['items'][1])['custody'] === 'awaiting_delivery'));
        config(['manufacturing.worker_progress' => false]);
        $this->get($url)->assertInertia(fn (Assert $p) => $p->where('progressEnabled', false)
            ->where('items.data', fn ($rows) => $rows->where('can_update', true)->isEmpty()));
    });
});

test('valid section changes write only progress, preserve snapshots and synchronize the parent', function (array $stages) {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    $before = workerItem($id);
    $prev = 0;
    $this->actingAs($fixture['worker']);
    foreach ($stages as $stage) {
        $this->patchJson(...workerSubmit($id, $stage, $prev))->assertOk()->assertJsonPath('saved', true);
        $prev = $stage * 20;
        $item = workerItem($id);
        expect($item->progress_percent)->toBe($prev)
            ->and($item->status)->toBe($stage === 5 ? 'completed' : 'in_progress')
            ->and($fixture['stock']->refresh()->status->value)->toBe($item->status)
            ->and([$item->unique_net_no, $item->net_type_id, $item->applied_unit_price])->toBe([$before->unique_net_no, $before->net_type_id, $before->applied_unit_price])
            ->and([$item->verified_at, $item->verified_by, $item->monthly_earning_id])->toBe([null, null, null]);
        if ($stage === 5) {
            expect(CarbonImmutable::parse($item->completed_at)->equalTo(CarbonImmutable::now()))->toBeTrue();
        }
    }
    expect(DB::table('iomdms.audit_logs')->where('entity_id', $id)->count())->toBe(count($stages));
})->with([[[1, 2, 4, 5]], [[3]], [[5]]]);

test('identical and stale writes preserve original completion and never decrease progress', function () {
    $fixture = workerManufacturingFixture();
    [$id, $other] = $fixture['items'];
    workerManufacturingDelivery($fixture, [$id => 'transferred', $other => 'transferred']);
    $this->actingAs($fixture['worker'])->patchJson(...workerSubmit($id, 0))->assertOk()->assertJsonPath('saved', false);
    $this->patchJson(...workerSubmit($id, 2))->assertOk();
    $this->patchJson(...workerSubmit($id, 1, 40))->assertUnprocessable();
    $this->patchJson(...workerSubmit($id, 4, 20))->assertUnprocessable();
    $this->patchJson(...workerSubmit($id, 2, 0))->assertOk()->assertJsonPath('saved', false);
    $this->patchJson(...workerSubmit($id, 5, 40))->assertOk();
    $completed = workerItem($id)->completed_at;
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
    $this->patchJson(...workerSubmit($id, 5, 40))->assertOk()->assertJsonPath('saved', false);
    $this->patchJson(...workerSubmit($id, 4, 100))->assertUnprocessable();
    expect(workerItem($id)->completed_at)->toBe($completed)
        ->and($fixture['stock']->refresh()->status->value)->toBe('in_progress')
        ->and(DB::table('iomdms.audit_logs')->where('entity_id', $id)->count())->toBe(2);
    DB::table('iomdms.stock_items')->where('item_id', $id)->update(['status' => 'verified', 'verified_by' => $fixture['supervisor']->user_id, 'verified_at' => $completed]);
    $this->patchJson(...workerSubmit($id, 5, 100))->assertUnprocessable();
    $this->patchJson(...workerSubmit($other, 5))->assertOk();
    expect($fixture['stock']->refresh()->status->value)->toBe('completed');
});

test('legacy non-stage progress is preserved until a valid forward stage is accepted', function () {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    DB::table('iomdms.stock_items')->where('item_id', $id)->update(['status' => 'in_progress', 'progress_percent' => 35]);
    $this->actingAs($fixture['worker'])->patchJson(...workerSubmit($id, 1, 35))->assertUnprocessable();
    expect(workerItem($id)->progress_percent)->toBe(35);
    $this->patchJson(...workerSubmit($id, 2, 35))->assertOk();
    expect(workerItem($id)->progress_percent)->toBe(40);
});

test('arbitrary input and tampered fields do not mutate items', function (array $body) {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    $this->actingAs($fixture['worker'])->patchJson(route('worker.weekly-stock.progress', $id), $body)
        ->assertUnprocessable();
    expect(workerItem($id)->progress_percent)->toBe(0);
})->with([
    ...array_map(fn ($value) => [['sections' => $value, 'expected_progress_percent' => 0]], [15, 25, 99, -1, 1.5, '2', '9223372036854775808', null, []]),
    ...array_map(fn ($key) => [['sections' => 1, 'expected_progress_percent' => 0, $key => 'tampered']], ['item_id', 'stock_id', 'worker_id', 'zone_id', 'unique_net_no', 'net_type_id', 'applied_unit_price', 'verified_by', 'monthly_earning_id', 'completed_at']),
]);

test('custody rejects missing, contradictory, failed or outbound evidence', function (string $scenario) {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    $line = [$id => 'transferred'];
    match ($scenario) {
        'absent' => null,
        'partial miss' => workerManufacturingDelivery($fixture, [$id => 'not_transferred'], ['status' => 'partial']),
        'failed' => workerManufacturingDelivery($fixture, $line, ['status' => 'failed']),
        'another receiver' => workerManufacturingDelivery($fixture, $line, ['to_user_id' => workerManufacturingFixture(1)['worker']->user_id]),
        'another header' => workerManufacturingDelivery($fixture, $line, ['stock_id' => workerManufacturingFixture(1)['stock']->getKey()]),
        'wrong stop' => workerManufacturingDelivery($fixture, $line, transport: workerManufacturingDelivery(workerManufacturingFixture(1), [])),
        'future' => workerManufacturingDelivery($fixture, $line, time: '2026-12-07T12:30:00+05:30'),
        'repeat delivery' => workerManufacturingDelivery($fixture, $line, transport: workerManufacturingDelivery($fixture, $line), time: '2026-12-07T08:00:00+05:30'),
        'outbound' => (function () use ($fixture, $line): void {
            $route = workerManufacturingDelivery($fixture, $line);
            workerManufacturingDelivery($fixture, $line, [
                'type' => 'worker_to_driver', 'from_user_id' => $fixture['worker']->user_id, 'to_user_id' => $route['driver'],
            ], $route, '2026-12-07T08:00:00+05:30');
        })(),
        'unscoped outbound' => (function () use ($fixture, $line): void {
            $route = workerManufacturingDelivery($fixture, $line);
            workerManufacturingDelivery($fixture, [], [
                'type' => 'worker_to_driver', 'from_user_id' => $fixture['worker']->user_id, 'to_user_id' => $route['driver'],
            ], $route, '2026-12-07T08:00:00+05:30');
        })(),
    };
    $this->actingAs($fixture['worker'])->patchJson(...workerSubmit($id, 1))
        ->assertUnprocessable()->assertJsonValidationErrors('delivery');
    expect(workerItem($id)->progress_percent)->toBe(0);
})->with(['absent', 'partial miss', 'failed', 'another receiver', 'another header', 'wrong stop', 'future', 'repeat delivery', 'outbound', 'unscoped outbound']);

test('cancelled and inconsistent batches fail without changing items or recording audit events', function (bool $cancelled) {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    $fixture['stock']->forceFill($cancelled ? ['status' => 'cancelled'] : ['planned_quantity' => 2])->save();
    $this->actingAs($fixture['worker'])->patchJson(...workerSubmit($id, 5))->assertUnprocessable()->assertJsonValidationErrors('progress');
    expect(workerItem($id)->progress_percent)->toBe(0)->and(DB::table('iomdms.audit_logs')->where('entity_id', $id)->exists())->toBeFalse();
})->with([true, false]);

test('worker authorization and route exposure fail closed', function (string $scenario, int $status) {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    $actor = $fixture['worker'];
    match ($scenario) {
        'guest' => $actor = null,
        'supervisor' => $actor = $fixture['supervisor'],
        'missing profile' => $actor = User::factory()->create(['role' => UserRole::Worker]),
        'unverified' => $actor->forceFill(['email_verified_at' => null])->save(),
        'inactive account' => $actor->forceFill(['account_status' => 'deactivated'])->save(),
        'inactive staff' => DB::table('iomdms.company_staff')->where('user_id', $actor->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'other worker' => $actor = workerManufacturingFixture(1)['worker'],
        'disabled' => config(['manufacturing.worker_progress' => false]),
        'production' => app()->instance('env', 'production'),
    };
    if ($actor !== null) {
        $this->actingAs($actor);
    }
    if ($scenario === 'production') {
        $this->withSession(['_token' => 'isolated-csrf-token'])->withHeader('X-CSRF-TOKEN', 'isolated-csrf-token');
    }
    try {
        $this->patchJson(...workerSubmit($id, 1))->assertStatus($status);
        expect(workerItem($id)->progress_percent)->toBe(0);
    } finally {
        app()->instance('env', 'testing');
    }
})->with([
    ['guest', 401], ['supervisor', 403], ['missing profile', 403], ['unverified', 403],
    ['inactive account', 401], ['inactive staff', 403], ['other worker', 404], ['disabled', 404], ['production', 404],
]);

test('audit failure rolls back the progress and parent writes', function () {
    $fixture = workerManufacturingFixture(1);
    $id = $fixture['items'][0];
    workerManufacturingDelivery($fixture, [$id => 'transferred']);
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'insert into "iomdms"."audit_logs"')) {
            throw new RuntimeException('Stop after transactional audit insert.');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->actingAs($fixture['worker'])->patchJson(...workerSubmit($id, 5)))
        ->toThrow(RuntimeException::class, 'Stop after transactional audit insert');
    expect(workerItem($id)->progress_percent)->toBe(0)
        ->and($fixture['stock']->refresh()->status->value)->toBe('planned')
        ->and(DB::table('iomdms.audit_logs')->where('entity_id', $id)->exists())->toBeFalse();
});
