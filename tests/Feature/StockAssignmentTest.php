<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Manufacturing\GenerateStockItems;
use App\Manufacturing\ProductionMonitoring;
use App\Models\NetType;
use App\Models\Stock;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Asia/Colombo'));
    $this->manager = completedStaffTestUser('manager');
    $this->supervisor = completedStaffTestUser('supervisor');
    $this->worker = completedStaffTestUser('outside_worker');
    $this->zone = DB::table('iomdms.outside_workers')->where('user_id', $this->worker->getKey())->value('zone_id');
    DB::table('iomdms.zones')->where('zone_id', $this->zone)->update(['delivery_day' => 1]);
    $this->assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId(['manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone, 'effective_from' => '2026-12-01', 'effective_to' => '2027-12-31', 'status' => 'active'], 'assignment_id');
    $this->net = NetType::query()->create(['type_name' => 'Assignment Net', 'unit_mfg_price' => '10.00']);
    DB::table('iomdms.worker_qualifications')->insert(['outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10]);
    $this->actingAs($this->supervisor);
});

function stockPlanPayload(TestCase $test, int $quantity = 3, string $week = '2026-12-21'): array
{
    return ['outside_worker_id' => $test->worker->getKey(), 'net_type_id' => $test->net->getKey(), 'planned_quantity' => $quantity, 'expected_week_start_date' => $week];
}
function stockPlanExpected(Stock $stock): array
{
    return ['confirmed' => true, 'expected' => ['outside_worker_id' => $stock->outside_worker_id, 'net_type_id' => $stock->net_type_id, 'week_start_date' => $stock->week_start_date->toDateString(), 'planned_quantity' => (int) $stock->getRawOriginal('planned_quantity')]];
}
function createStockPlan(TestCase $test, int $quantity = 3, string $week = '2026-12-21'): Stock
{
    $test->post(route('supervisor.stock-assignment.store'), stockPlanPayload($test, $quantity, $week))->assertRedirect()->assertSessionHasNoErrors();

    return Stock::query()->where('outside_worker_id', $test->worker->getKey())
        ->whereDate('week_start_date', $week)->where('status', StockStatus::Planned->value)->sole();
}

test('upcoming delivery weeks are calculated strictly after today for every delivery day', function (int $day, string $start, string $end) {
    DB::table('iomdms.zones')->where('zone_id', $this->zone)->update(['delivery_day' => $day]);
    $this->get(route('supervisor.stock-assignment.index'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('period.start', $start)->where('period.end', $end));
    $stock = createStockPlan($this, 3, $start);
    expect($stock->net_type_id)->toBe($this->net->getKey())->and($stock->week_start_date->toDateString())->toBe($start);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with([[1, '2026-12-21', '2026-12-28'], [2, '2026-12-22', '2026-12-29'], [3, '2026-12-23', '2026-12-30'], [4, '2026-12-24', '2026-12-31'], [5, '2026-12-25', '2027-01-01'], [6, '2026-12-26', '2027-01-02'], [7, '2026-12-27', '2027-01-03']]);

test('past arbitrary future and manually selected weeks are rejected', function () {
    foreach (['2026-12-07', '2026-12-28', '2026-12-23'] as $week) {
        $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this, 3, $week))->assertUnprocessable();
    }
    $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this) + ['week_start_date' => '2026-12-21'])->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
    $this->assertDatabaseCount('iomdms.stocks', 0);
});

test('simulated year transition uses the selected current or upcoming delivery week when planning', function (string $view, string $start, string $end) {
    // The real test date remains 20 December; only the approved business clock advances.
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true,
        'business_clock.read_private_file' => false, 'business_clock.datetime' => '2026-12-28 08:00:00', 'app.debug' => true]);
    $this->get(route('supervisor.stock-assignment.index', ['week' => $view]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p
            ->where('weeks.current.start', '2026-12-28')->where('weeks.current.end', '2027-01-04')
            ->where('weeks.upcoming.start', '2027-01-04')->where('weeks.upcoming.end', '2027-01-11')
            ->where('period.start', $start)->where('canPlan', true)->has('stocks.data', 0));
    $this->post(route('supervisor.stock-assignment.store'), stockPlanPayload($this, 3, $start))
        ->assertRedirect()->assertSessionHasNoErrors()
        ->assertInertiaFlash('stockPlan.week_start_date', $start)
        ->assertInertiaFlash('stockPlan.week_end', $end);
    expect(Stock::query()->sole()->week_start_date->toDateString())->toBe($start);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this, 3, '2026-12-21'))
        ->assertUnprocessable()->assertJsonValidationErrors('week');
})->with([
    ['current', '2026-12-28', '2027-01-03'],
    ['upcoming', '2027-01-04', '2027-01-10'],
]);

test('zone delivery week views use real history and synchronize the selected planning period', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', Stock::BUSINESS_TIMEZONE));
    $ids = [];
    foreach (['2026-12-21', '2026-12-14', '2026-12-07'] as $week) {
        $ids[$week] = DB::table('iomdms.stocks')->insertGetId([
            'outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 1,
            'week_start_date' => $week, 'status' => $week === '2026-12-14' ? 'in_progress' : 'planned',
        ], 'stock_id');
    }
    DB::table('iomdms.stock_items')->insert(['stock_id' => $ids['2026-12-14'], 'net_type_id' => $this->net->getKey(), 'unique_net_no' => 'HISTORY-FILTER-NET', 'applied_unit_price' => '10.00', 'status' => 'in_progress', 'progress_percent' => 20]);
    $outsider = completedStaffTestUser('outside_worker');
    DB::table('iomdms.stocks')->insert(['outside_worker_id' => $outsider->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 1, 'week_start_date' => '2026-11-30', 'status' => 'planned']);
    $this->postJson(route('supervisor.stock-assignment.store', ['week' => 'previous', 'week_start' => '2026-12-14']), stockPlanPayload($this, 3, '2026-12-14'))
        ->assertUnprocessable()->assertJsonValidationErrors('week');
    $upcoming = createStockPlan($this, 3, '2026-12-28');
    foreach (['current' => $ids['2026-12-21'], 'upcoming' => $upcoming->getKey()] as $view => $id) {
        $this->get(route('supervisor.stock-assignment.index', ['week' => $view]))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('period.start', $view === 'current' ? '2026-12-21' : '2026-12-28')->where('period.end', $view === 'current' ? '2026-12-28' : '2027-01-04')
            ->where('weeks.current.start', '2026-12-21')->where('weeks.current.end', '2026-12-28')
            ->where('weeks.previous.0.start', '2026-12-14')->where('weeks.previous.1.start', '2026-12-07')
            ->has('weeks.previous', 2)->has('stocks.data', 1)->where('stocks.data.0.stock_id', $id));
    }
    $this->get(route('supervisor.stock-assignment.index', ['week' => 'previous']))->assertInertia(fn (Assert $p) => $p
        ->where('filters.week_start', '2026-12-14')->where('viewingPeriod.end', '2026-12-21')->has('stocks.data', 1));
    $this->get(route('supervisor.stock-assignment.index', ['week' => 'previous', 'week_start' => '2026-12-14', 'state' => 'in_progress', 'search' => $this->net->type_name]))
        ->assertInertia(fn (Assert $p) => $p->has('stocks.data', 1)->where('stocks.data.0.stock_id', $ids['2026-12-14'])->has('weeks.previous', 2));
    $this->get(route('supervisor.stock-assignment.index', ['week' => 'previous', 'week_start' => '2026-12-07', 'state' => 'in_progress']))
        ->assertInertia(fn (Assert $p) => $p->has('stocks.data', 0)->has('weeks.previous', 2));
    $this->get(route('supervisor.stock-assignment.index', ['week' => 'all']))->assertInertia(fn (Assert $p) => $p->has('stocks.data', 4)->where('viewingPeriod', null));
    $this->getJson(route('supervisor.stock-assignment.index', ['week' => 'previous', 'week_start' => '2026-11-30']))
        ->assertUnprocessable()->assertJsonValidationErrors('week_start');
    $this->getJson(route('supervisor.stock-assignment.index', ['week' => 'previous', 'week_start' => '2027-01-04']))
        ->assertUnprocessable()->assertJsonValidationErrors('week_start');
});

test('previous week view is empty when no visible historical stock exists', function () {
    createStockPlan($this);
    $this->get(route('supervisor.stock-assignment.index', ['week' => 'previous']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('weeks.previous', 0)->has('stocks.data', 0)->where('viewingPeriod', null)->where('period.start', '2026-12-21'));
});

test('stock status filter selects in progress stock and combines with search', function () {
    $planned = createStockPlan($this);
    $progress = new Stock;
    $progress->forceFill(['outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'week_start_date' => '2026-12-14', 'planned_quantity' => 1, 'status' => StockStatus::InProgress])->saveOrFail();
    DB::table('iomdms.stock_items')->insert(['stock_id' => $progress->getKey(), 'net_type_id' => $this->net->getKey(), 'unique_net_no' => 'FILTER-NET', 'applied_unit_price' => '10.00', 'status' => 'in_progress', 'progress_percent' => 20]);
    $this->get(route('supervisor.stock-assignment.index', ['state' => 'in_progress', 'search' => $this->net->type_name]))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->where('filters.state', 'in_progress')->has('stocks.data', 1)
        ->where('stocks.data.0.stock_id', $progress->getKey())->where('stocks.data.0.status', 'in_progress'));
    $this->get(route('supervisor.stock-assignment.index', ['state' => 'in_progress', 'search' => 'No matching net']))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->has('stocks.data', 0));
    $this->get(route('supervisor.stock-assignment.index'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('stocks.data', 2));
    expect($planned->fresh()->status)->toBe(StockStatus::Planned);
});

test('wizard returns the saved plan identity and edits the same record before explicit assignment', function () {
    $response = $this->post(route('supervisor.stock-assignment.store'), stockPlanPayload($this));
    $stock = Stock::query()->sole();
    $response->assertRedirect(route('supervisor.stock-assignment.index'))->assertSessionHasNoErrors()
        ->assertInertiaFlash('stockPlan.stock_id', $stock->getKey())
        ->assertInertiaFlash('stockPlan.status', 'planned')
        ->assertInertiaFlash('stockPlan.worker_name', $this->worker->name)
        ->assertInertiaFlash('stockPlan.type_name', $this->net->type_name)
        ->assertInertiaFlash('stockPlan.week_start_date', '2026-12-21')
        ->assertInertiaFlash('stockPlan.week_end', '2026-12-27');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->patch(route('supervisor.stock-assignment.update', $stock->getKey()), stockPlanPayload($this, 5) + stockPlanExpected($stock))
        ->assertRedirect(route('supervisor.stock-assignment.index'))->assertSessionHasNoErrors()
        ->assertInertiaFlash('stockPlan.stock_id', $stock->getKey())
        ->assertInertiaFlash('stockPlan.planned_quantity', 5);
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $stock->refresh();
    $payload = stockPlanExpected($stock);
    $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), array_replace($payload, ['confirmed' => false]))
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->assertDatabaseMissing('iomdms.audit_logs', ['action' => 'stock.nets_assigned']);
    $this->post(route('supervisor.stock-assignment.assign', $stock->getKey()), $payload)->assertRedirect(route('supervisor.stock-assignment.index'))->assertSessionHasNoErrors();
    $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), $payload)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseCount('iomdms.stock_items', 5);
    expect($stock->fresh()->status)->toBe(StockStatus::NetsAssigned)
        ->and(DB::table('iomdms.audit_logs')->where('action', 'stock.nets_assigned')->count())->toBe(1);
});

test('one non cancelled stock per worker week is enforced and cancellation releases the worker', function () {
    $first = createStockPlan($this, 3);
    $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this, 6))->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->get(route('supervisor.stock-assignment.index'))->assertInertia(fn (Assert $p) => $p->where('workers.0.stock_id', $first->getKey())->has('stocks.data', 1));
    try {
        DB::transaction(fn () => DB::table('iomdms.stocks')->insert(['outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 2, 'week_start_date' => '2026-12-21', 'status' => 'planned']));
        $this->fail('PostgreSQL must reject duplicate typed Worker/week stocks.');
    } catch (UniqueConstraintViolationException $exception) {
        expect($exception->errorInfo[0])->toBe('23505');
    }
    $this->post(route('supervisor.stock-assignment.cancel', $first->getKey()), stockPlanExpected($first))->assertRedirect(route('supervisor.stock-assignment.index'))->assertSessionHasNoErrors();
    $this->get(route('supervisor.stock-assignment.index'))->assertInertia(fn (Assert $p) => $p->where('workers.0.stock_id', null));
    $replacement = createStockPlan($this, 7);
    $this->post(route('supervisor.stock-assignment.assign', $replacement->getKey()), stockPlanExpected($replacement))->assertRedirect(route('supervisor.stock-assignment.index'))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.stock_items', 7);
    expect($first->fresh()->status)->toBe(StockStatus::Cancelled)->and($replacement->fresh()->status)->toBe(StockStatus::NetsAssigned);
});

test('overlapping legacy commitments still reduce weekly capacity', function () {
    DB::table('iomdms.stocks')->insert(['outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'planned_quantity' => 8, 'week_start_date' => '2026-12-20', 'status' => 'planned']);
    $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this, 3))->assertUnprocessable()->assertJsonValidationErrors('planned_quantity');
    createStockPlan($this, 2);
});

test('NET popup exposes only owned verified zone stock without old batch navigation', function () {
    config(['manufacturing.weekly_stock_allocation' => true]);
    $stock = createStockPlan($this);
    $this->post(route('supervisor.stock-assignment.assign', $stock->getKey()), stockPlanExpected($stock))->assertRedirect(route('supervisor.stock-assignment.index'));
    $this->getJson(route('supervisor.stock-assignment.nets', $stock->getKey()))->assertOk()->assertJsonCount(3, 'nets')->assertJsonStructure(['nets' => [['item_id', 'unique_net_no', 'type_name', 'status']]]);
    $this->get(route('supervisor.weekly-stock.items', $stock->getKey()))->assertRedirect(route('supervisor.stock-assignment.index'));
    $this->get(route('supervisor.weekly-stock.allocation.show', $stock->getKey()))->assertRedirect(route('supervisor.stock-assignment.index'));
    $this->actingAs(completedStaffTestUser('supervisor'));
    $this->getJson(route('supervisor.stock-assignment.nets', $stock->getKey()))->assertNotFound();
    $this->actingAs(completedStaffTestUser('outside_worker'));
    $this->getJson(route('supervisor.stock-assignment.nets', $stock->getKey()))->assertForbidden();
});

test('assignment creates exactly the chosen type at the current price and makes stock immutable', function () {
    $stock = createStockPlan($this);
    $version = stockPlanExpected($stock);
    $this->net->forceFill(['unit_mfg_price' => '12.50'])->save();
    $this->post(route('supervisor.stock-assignment.assign', $stock->getKey()), $version)->assertRedirect()->assertSessionHasNoErrors();
    $summary = app(ProductionMonitoring::class)->dashboard('2026-12-21', $this->zone, false, [])['summary'];
    expect($summary['inconsistentBatches'])->toBe(0)->and($summary['allocated'])->toBe(3);
    $rows = DB::table('iomdms.stock_items')->get();
    expect($rows)->toHaveCount(3)->and($rows->pluck('unique_net_no')->unique())->toHaveCount(3);
    foreach ($rows as $row) {
        expect($row->net_type_id)->toBe($this->net->getKey())->and($row->applied_unit_price)->toBe('12.50')->and($row->unique_net_no)->toMatch('/^NET-[0-9]{6,}$/');
    }
    $sequence = DB::selectOne('SELECT last_value,is_called FROM iomdms.stock_item_net_no_seq');
    $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), $version)->assertUnprocessable();
    $this->patchJson(route('supervisor.stock-assignment.update', $stock->getKey()), stockPlanPayload($this, 4) + $version)->assertUnprocessable();
    $this->postJson(route('supervisor.stock-assignment.cancel', $stock->getKey()), $version)->assertUnprocessable();
    $this->postJson(route('supervisor.weekly-stock.cancel', $stock->getKey()))->assertUnprocessable();
    expect(DB::selectOne('SELECT last_value,is_called FROM iomdms.stock_item_net_no_seq'))->toEqual($sequence);
    $this->assertDatabaseCount('iomdms.stock_items', 3);
    expect($stock->fresh()->getRawOriginal('planned_quantity'))->toBe(3)->and($stock->fresh()->status)->toBe(StockStatus::NetsAssigned);
});

test('draft edits revalidate capacity and stale versions cannot overwrite a plan', function () {
    $stock = createStockPlan($this);
    $version = stockPlanExpected($stock);
    $this->patch(route('supervisor.stock-assignment.update', $stock->getKey()), stockPlanPayload($this, 5) + $version)->assertRedirect()->assertSessionHasNoErrors();
    $this->patchJson(route('supervisor.stock-assignment.update', $stock->getKey()), stockPlanPayload($this, 6) + $version)->assertUnprocessable()->assertJsonValidationErrors('stock');
    $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), $version)->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});

test('qualification eligibility and verified zone ownership apply to all writes with the required photo policy', function (string $reason) {
    config(['onboarding.profile_photo_required' => true]);
    $stock = createStockPlan($this);
    match ($reason) {
        'zone' => DB::table('iomdms.outside_workers')->where('user_id', $this->worker->getKey())->update(['zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Other', 'delivery_day' => 1], 'zone_id')]),
        'photo' => Storage::disk('local')->delete($this->worker->profile_pic),
        'inactive' => $this->worker->forceFill(['account_status' => 'deactivated'])->save(),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $this->worker->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'disqualified' => DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $this->worker->getKey())->update(['status' => 'disqualified']),
        'net inactive' => $this->net->forceFill(['status' => 'inactive'])->save(),
    };
    $response = $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), stockPlanExpected($stock));
    if (in_array($reason, ['zone', 'photo', 'inactive', 'onboarding'], true)) {
        $response->assertNotFound();
    } else {
        $response->assertUnprocessable();
    }
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with(['zone', 'photo', 'inactive', 'onboarding', 'disqualified', 'net inactive']);

test('assignment respects the active delivery week and rejects expired plans', function () {
    $stock = createStockPlan($this);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00', 'Asia/Colombo'));
    $this->post(route('supervisor.stock-assignment.assign', $stock->getKey()), stockPlanExpected($stock))->assertRedirect()->assertSessionHasNoErrors();
    $other = createStockPlan($this, 2, '2026-12-28');
    $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Asia/Colombo'));
    $this->postJson(route('supervisor.stock-assignment.assign', $other->getKey()), stockPlanExpected($other))->assertUnprocessable()->assertJsonValidationErrors('week');
});

test('no assignment and other account roles cannot plan stock', function () {
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->delete();
    $this->get(route('supervisor.stock-assignment.index'))->assertInertia(fn (Assert $p) => $p->where('hasZone', false)->where('canPlan', false));
    $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this))->assertForbidden();
    foreach (['admin', 'manager', 'delivery_staff', 'outside_worker'] as $role) {
        $this->actingAs(completedStaffTestUser($role));
        $this->postJson(route('supervisor.stock-assignment.store'), stockPlanPayload($this))->assertForbidden();
    }
    $this->assertDatabaseCount('iomdms.stocks', 0);
});

test('NET generation failures roll back every item and the assignment audit', function () {
    $stock = createStockPlan($this);
    Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'insert into "iomdms"."stock_items"')) {
            throw new QueryException('pgsql', 'Synthetic assignment failure', [], new RuntimeException('Synthetic failure'));
        }
    });
    try {
        $this->postJson(route('supervisor.stock-assignment.assign', $stock->getKey()), stockPlanExpected($stock))->assertUnprocessable()->assertJsonValidationErrors('stock');
    } finally {
        Event::forget(QueryExecuted::class);
    }
    $this->assertDatabaseCount('iomdms.stock_items', 0);
    $this->assertDatabaseMissing('iomdms.audit_logs', ['action' => 'stock.nets_assigned']);
    expect($stock->fresh()->status)->toBe(StockStatus::Planned);
});

test('central allocator refuses mixed types for a typed stock even through legacy callers', function () {
    $stock = createStockPlan($this);
    $other = NetType::query()->create(['type_name' => 'Second type', 'unit_mfg_price' => '4.00']);
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => $this->supervisor);
    $request->setLaravelSession(app('session')->driver());
    $request->session()->put(EnforceActiveAccountSession::FINGERPRINT_KEY, $this->supervisor->sessionFingerprint());
    $expected = stockPlanExpected($stock)['expected'];
    unset($expected['net_type_id']);
    expect(fn () => app(GenerateStockItems::class)->generate($this->supervisor, $stock->getKey(), $expected, [['net_type_id' => $this->net->getKey(), 'quantity' => 2], ['net_type_id' => $other->getKey(), 'quantity' => 1]], [$this->net->getKey() => '10.00', $other->getKey() => '4.00'], $request))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('iomdms.stock_items', 0);
});
