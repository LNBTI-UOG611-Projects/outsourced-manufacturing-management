<?php

use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function weeklyStockStaff(UserRole $role, string $name, string $account = 'active', string $staff = 'active'): User
{
    $user = User::factory()->create(['role' => $role, 'name' => $name, 'account_status' => $account]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $user->user_id, 'employee_code' => 'W-'.Str::uuid(), 'onboarding_status' => $staff === 'active' ? 'completed' : 'pending', 'onboarding_completed_at' => $staff === 'active' ? now() : null]);

    return $user;
}

function weeklyStockWorker(string $zone, string $name, string $account = 'active', string $staff = 'active'): User
{
    $user = weeklyStockStaff(UserRole::Worker, $name, $account, $staff);
    DB::table('iomdms.outside_workers')->insert([
        'user_id' => $user->user_id, 'zone_id' => $zone, 'address' => 'Weekly Stock fixture address',
    ]);

    return $user;
}

function weeklyStockAssignment(User $manager, User $supervisor, string $zone, string $from = '2026-11-30'): string
{
    $id = (string) Str::uuid();
    DB::table('iomdms.supervisor_zone_assignments')->insert([
        'assignment_id' => $id, 'manager_id' => $manager->user_id, 'supervisor_id' => $supervisor->user_id,
        'zone_id' => $zone, 'effective_from' => $from, 'effective_to' => '2099-12-31', 'status' => 'active',
    ]);

    return $id;
}

function weeklyStockRecord(User $worker, string $week, int $quantity = 5, string $status = 'planned'): string
{
    $id = (string) Str::uuid();
    DB::table('iomdms.stocks')->insert([
        'stock_id' => $id, 'outside_worker_id' => $worker->user_id, 'week_start_date' => $week,
        'planned_quantity' => $quantity, 'status' => $status,
    ]);

    return $id;
}

beforeEach(function () {
    // The feature fixtures and listing run inside the same RefreshDatabase transaction.
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 09:00:00', Stock::BUSINESS_TIMEZONE));
    $this->manager = weeklyStockStaff(UserRole::Manager, 'Weekly Manager');
    $this->supervisor = weeklyStockStaff(UserRole::Supervisor, 'Weekly Supervisor');
    $this->otherSupervisor = weeklyStockStaff(UserRole::Supervisor, 'Other Supervisor');
    DB::table('iomdms.managers')->insert(['user_id' => $this->manager->user_id]);
    DB::table('iomdms.supervisors')->insert([
        ['user_id' => $this->supervisor->user_id], ['user_id' => $this->otherSupervisor->user_id],
    ]);
    $this->zone = (string) Str::uuid();
    $this->otherZone = (string) Str::uuid();
    DB::table('iomdms.zones')->insert([
        ['zone_id' => $this->zone, 'zone_name' => 'North Zone', 'delivery_day' => 3],
        ['zone_id' => $this->otherZone, 'zone_name' => 'South Zone', 'delivery_day' => 4],
    ]);
    $this->worker = weeklyStockWorker($this->zone, 'Active Worker');
    $this->otherWorker = weeklyStockWorker($this->otherZone, 'Hidden Worker');
    $this->assignment = weeklyStockAssignment($this->manager, $this->supervisor, $this->zone);
    weeklyStockAssignment($this->manager, $this->otherSupervisor, $this->otherZone);
    $this->batchInput = [
        'outside_worker_id' => $this->worker->user_id,
        'week_start_date' => '2026-11-30', 'planned_quantity' => '12',
    ];
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('listing only exposes current-zone batches and scoped worker options', function () {
    legacyAssignmentConflicts();
    $inactive = weeklyStockWorker($this->zone, 'Inactive Worker', staff: 'inactive');
    $visible = weeklyStockRecord($inactive, '2026-11-23', status: 'completed');
    weeklyStockRecord($this->otherWorker, '2026-11-23');
    $former = weeklyStockAssignment($this->manager, $this->supervisor, $this->otherZone);
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $former)->update(['effective_to' => '2026-11-30', 'status' => 'ended']);

    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/weekly-stock/index')
            ->where('currentWeek', '2026-11-30')->where('zone', 'North Zone')->where('assignmentConflict', false)
            ->has('workers', 2)->where('workers.0.user_id', $this->worker->user_id)->where('workers.0.eligible', true)
            ->where('workers.1.user_id', $inactive->user_id)->where('workers.1.eligible', false)
            ->missing('workers.0.address')->missing('workers.0.email')
            ->has('batches.data', 1)->where('batches.data.0.stock_id', $visible)
            ->where('batches.data.0.zone_name', 'North Zone')->where('batches.data.0.status', 'completed'));
});

test('a planned UUID batch saves for the current or a future week with zero items', function (string $week, string $quantity) {
    $this->actingAs($this->supervisor)->post(route('supervisor.weekly-stock.store'), [
        ...$this->batchInput, 'week_start_date' => $week, 'planned_quantity' => $quantity,
    ])->assertSessionHasNoErrors()->assertRedirect(route('supervisor.weekly-stock.index'));

    $stock = DB::table('iomdms.stocks')->sole();
    expect(Str::isUuid($stock->stock_id))->toBeTrue()
        ->and($stock->outside_worker_id)->toBe($this->worker->user_id)
        ->and($stock->week_start_date)->toBe($week)
        ->and($stock->planned_quantity)->toBe((int) $quantity)
        ->and($stock->status)->toBe('planned');
    $this->assertDatabaseCount('iomdms.stock_items', 0);
})->with(['current' => ['2026-11-30', '12'], 'future at application limit' => ['2026-12-07', '1000']]);

test('the production week rolls over at midnight in Colombo', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 18:35:00', 'UTC'));
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('currentWeek', '2026-12-07'));
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
});

test('a non-cancelled stock blocks a second stock for the same worker and week', function (string $status) {
    $this->actingAs($this->supervisor)->post(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertSessionHasNoErrors()->assertRedirect(route('supervisor.weekly-stock.index'));
    DB::table('iomdms.stocks')->update(['status' => $status]);

    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'planned_quantity' => 20])
        ->assertUnprocessable()->assertJsonPath('errors.week_start_date.0', 'This worker already has a stock for the selected week.');
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseHas('iomdms.stocks', ['status' => $status, 'planned_quantity' => 12]);
})->with(['planned', 'in_progress', 'completed']);

test('the list supports week and worker filters within the current zone', function () {
    $second = weeklyStockWorker($this->zone, 'Second Worker');
    weeklyStockRecord($this->worker, '2026-11-23');
    $matching = weeklyStockRecord($this->worker, '2026-11-30');
    weeklyStockRecord($second, '2026-11-30');
    weeklyStockRecord($this->otherWorker, '2026-11-30');

    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->has('workers', 2)->has('batches.data', 3));
    foreach ([['week_start_date' => '2026-12-02'], ['outside_worker_id' => $this->worker->user_id]] as $filter) {
        $this->get(route('supervisor.weekly-stock.index', $filter))
            ->assertInertia(fn (Assert $page) => $page->has('batches.data', 2));
    }

    $this->get(route('supervisor.weekly-stock.index', [
        'outside_worker_id' => strtoupper($this->worker->user_id), 'week_start_date' => '2026-12-02',
    ]))->assertInertia(fn (Assert $page) => $page->has('batches.data', 1)->where('batches.data.0.stock_id', $matching)
        ->where('filters.week_start_date', '2026-11-30')->missing('filters.zone_id'));
});

test('pagination stays scoped and carries the active filters', function () {
    $firstWeek = CarbonImmutable::parse('2026-11-30');
    foreach (range(0, 20) as $weeksAgo) {
        weeklyStockRecord($this->worker, $firstWeek->subWeeks($weeksAgo)->toDateString());
    }
    weeklyStockRecord($this->otherWorker, '2026-11-30');
    weeklyStockRecord(weeklyStockWorker($this->zone, 'Second Worker'), '2026-12-07');
    $filters = ['outside_worker_id' => $this->worker->user_id];
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index', [...$filters, 'zone_id' => $this->otherZone]))
        ->assertInertia(fn (Assert $page) => $page->has('batches.data', 20)->where('batches.total', 21)
            ->where('batches.next_page_url', route('supervisor.weekly-stock.index', [...$filters, 'page' => 2])));
    $this->get(route('supervisor.weekly-stock.index', [...$filters, 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->has('batches.data', 1)->where('batches.current_page', 2));
});

test('invalid batch fields are rejected without writing a stock row', function (string $field, mixed $value) {
    $this->actingAs($this->supervisor)->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with([
    'missing worker' => ['outside_worker_id', null],
    'malformed worker' => ['outside_worker_id', 'not-a-uuid'],
    'nonexistent worker' => ['outside_worker_id', '00000000-0000-4000-8000-000000000001'],
    'missing week' => ['week_start_date', null],
    'invalid date' => ['week_start_date', '2026-11-31'],
    'noncanonical date' => ['week_start_date', '30-11-2026'],
    'non-Monday' => ['week_start_date', '2026-12-01'],
    'past week' => ['week_start_date', '2026-11-23'],
    'missing quantity' => ['planned_quantity', null],
    'zero quantity' => ['planned_quantity', '0'],
    'negative quantity' => ['planned_quantity', '-1'],
    'fractional quantity' => ['planned_quantity', '1.5'],
    'boolean quantity' => ['planned_quantity', true],
    'above allocation maximum' => ['planned_quantity', '1001'],
    'integer overflow' => ['planned_quantity', '2147483648'],
    'client-selected status' => ['status', 'completed'],
    'client-supplied null status' => ['status', null],
]);

test('inactive worker accounts and staff profiles are ineligible', function (string $account, string $staff) {
    $worker = weeklyStockWorker($this->zone, 'Ineligible Worker', $account, $staff);
    $this->actingAs($this->supervisor)->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'outside_worker_id' => $worker->user_id])
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with(['inactive account' => ['deactivated', 'active'], 'inactive staff' => ['active', 'inactive']]);

test('guests and unverified Supervisors cannot list or create batches', function (bool $signedIn) {
    if ($signedIn) {
        $this->supervisor->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($this->supervisor);
    }
    $expected = route($signedIn ? 'verification.notice' : 'login');
    $this->get(route('supervisor.weekly-stock.index'))->assertRedirect($expected);
    $this->post(route('supervisor.weekly-stock.store'), $this->batchInput)->assertRedirect($expected);
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with(['guest' => false, 'unverified' => true]);

test('other roles are denied even if a Supervisor profile exists', function (UserRole $role) {
    $this->supervisor->forceFill(['role' => $role])->save();
    $this->actingAs($this->supervisor);
    $this->get(route('supervisor.weekly-stock.index'))->assertForbidden();
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)->assertForbidden();
    $this->assertDatabaseCount('iomdms.stocks', 0);
})->with([UserRole::Admin, UserRole::Manager, UserRole::Driver, UserRole::Worker]);

test('a Supervisor account without a profile is denied before validation', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Supervisor]));
    $this->get(route('supervisor.weekly-stock.index'))->assertRedirect(route('onboarding.show'));
    $this->postJson(route('supervisor.weekly-stock.store'))->assertForbidden();
});

test('invalid assignment statuses and dates deny access to a zone', function (string $status, string $from, ?string $to) {
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)
        ->update(['status' => $status, 'effective_from' => $from, 'effective_to' => $to ?? '2099-12-31', ...($status === 'cancelled' ? assignmentTestCancellation() : [])]);
    weeklyStockRecord($this->worker, '2026-11-30');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', null)->where('assignmentConflict', false)->has('workers', 0)->has('batches.data', 0));
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->assertDatabaseCount('iomdms.stocks', 1);
})->with([
    'expired' => ['active', '2026-11-30', '2026-12-04'],
    'future' => ['active', '2026-12-07', null],
    'scheduled future' => ['active', '2026-12-07', '2099-12-31'],
    'scheduled expired' => ['active', '2026-11-30', '2026-12-04'],
    'cancelled' => ['cancelled', '2026-11-30', null],
    'ended' => ['ended', '2026-11-30', null],
]);

test('one assignment must cover the action date and the full Monday through Sunday week', function (string $from, ?string $to, string $week, ?string $error) {
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)
        ->update(['effective_from' => $from, 'effective_to' => $to ?? '2099-12-31']);
    $response = $this->actingAs($this->supervisor)->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => $week]);
    if ($error === null) {
        $response->assertRedirect(route('supervisor.weekly-stock.index'));
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors($error);
    }
    $this->assertDatabaseCount('iomdms.stocks', $error === null ? 1 : 0);
})->with([
    'inclusive Monday and Sunday' => ['2026-11-30', '2026-12-06', '2026-11-30', null],
    'open end' => ['2026-11-30', null, '2026-11-30', null],
    'starts after Monday' => ['2026-12-01', null, '2026-11-30', 'week_start_date'],
    'ends before Sunday' => ['2026-11-30', '2026-12-05', '2026-11-30', 'week_start_date'],
    'ends before future Sunday' => ['2026-11-30', '2026-12-12', '2026-12-07', 'week_start_date'],
    'future week without action-date access' => ['2026-12-07', null, '2026-12-07', 'outside_worker_id'],
]);

test('creation uses the worker zone from the database and ignores forged zone values', function () {
    $this->actingAs($this->supervisor);
    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'outside_worker_id' => $this->otherWorker->user_id, 'zone_id' => $this->zone])
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id')->assertDontSee('Hidden Worker');
    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'zone_id' => [$this->otherZone]])
        ->assertRedirect(route('supervisor.weekly-stock.index'));
    expect(DB::table('iomdms.stocks')->sole()->outside_worker_id)->toBe($this->worker->user_id);
});

test('tampered or inconsistent filters cannot return out-of-scope batches or options', function () {
    weeklyStockRecord($this->otherWorker, '2026-11-30');
    $this->actingAs($this->supervisor);
    foreach ([['outside_worker_id' => $this->otherWorker->user_id], ['week_start_date' => 'Not a date']] as $filters) {
        $this->getJson(route('supervisor.weekly-stock.index', $filters))
            ->assertNotFound()->assertDontSee('Hidden Worker')->assertDontSee('South Zone');
    }
    $this->get(route('supervisor.weekly-stock.index', ['zone_id' => $this->otherZone]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->has('workers', 1)->has('batches.data', 0)->missing('filters.zone_id'));
});

test('worker relocation between listing and submission is rechecked', function () {
    $historical = weeklyStockRecord($this->worker, '2026-11-23');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('workers.0.user_id', $this->worker->user_id));
    DB::table('iomdms.outside_workers')->where('user_id', $this->worker->user_id)->update(['zone_id' => $this->otherZone]);

    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->has('batches.data', 0)->has('workers', 0));
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $historical, 'outside_worker_id' => $this->worker->user_id]);
    $this->assertDatabaseCount('iomdms.stocks', 1);
});

test('assignment revocation after listing is rechecked on submit', function () {
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))->assertOk();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(assignmentTestCancellation());
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->assertDatabaseCount('iomdms.stocks', 0);
});

test('batch setup leaves existing stock items, qualifications, and net type rates intact', function () {
    $type = NetType::query()->create(['type_name' => 'Weekly Cargo Fixture', 'unit_mfg_price' => '125.50']);
    $stock = weeklyStockRecord($this->worker, '2026-11-23', 1, 'completed');
    $qualification = ['outside_worker_id' => $this->worker->user_id, 'net_type_id' => $type->net_type_id, 'weekly_capacity' => 1];
    DB::table('iomdms.worker_qualifications')->insert($qualification);
    $item = ['stock_id' => $stock, 'net_type_id' => $type->net_type_id, 'unique_net_no' => 'WEEKLY-OLD-NET', 'applied_unit_price' => '95.00'];
    DB::table('iomdms.stock_items')->insert($item);

    $this->actingAs($this->supervisor)->post(route('supervisor.weekly-stock.store'), [
        ...$this->batchInput, 'net_type_id' => $type->net_type_id, 'applied_unit_price' => '1.00',
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.stocks', 2);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stock, 'planned_quantity' => 1, 'status' => 'completed']);
    $this->assertDatabaseCount('iomdms.stock_items', 1);
    $this->assertDatabaseHas('iomdms.stock_items', $item);
    $this->assertDatabaseHas('iomdms.worker_qualifications', $qualification);
    expect($type->refresh()->unit_mfg_price)->toBe('125.50');
});

test('a Planned batch can change worker, production week and quantity in the assigned zone', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $replacement = weeklyStockWorker($this->zone, 'Second Worker');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.manageable', true));

    $this->patch(route('supervisor.weekly-stock.update', $stockId), [
        'outside_worker_id' => $replacement->user_id, 'week_start_date' => '2026-12-07',
        'planned_quantity' => '18', 'zone_id' => $this->otherZone,
    ])->assertSessionHasNoErrors()->assertRedirect(route('supervisor.weekly-stock.index'));

    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseHas('iomdms.stocks', [
        'stock_id' => $stockId, 'outside_worker_id' => $replacement->user_id,
        'week_start_date' => '2026-12-07', 'planned_quantity' => 18, 'status' => 'planned',
    ]);
    $this->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.zone_name', 'North Zone'));
});

test('invalid edits leave the batch unchanged', function (string $field, mixed $value) {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $this->actingAs($this->supervisor)
        ->patchJson(route('supervisor.weekly-stock.update', $stockId), [...$this->batchInput, $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseHas('iomdms.stocks', [
        'stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id,
        'week_start_date' => '2026-11-30', 'planned_quantity' => 5, 'status' => 'planned',
    ]);
})->with([
    'malformed worker' => ['outside_worker_id', 'bogus'],
    'past week' => ['week_start_date', '2026-11-23'],
    'non-Monday' => ['week_start_date', '2026-12-08'],
    'zero quantity' => ['planned_quantity', '0'],
    'fractional quantity' => ['planned_quantity', '1.5'],
    'above allocation maximum' => ['planned_quantity', '1001'],
    'integer overflow' => ['planned_quantity', '2147483648'],
    'client status' => ['status', 'cancelled'],
]);

test('editing requires both current batch access and an eligible replacement with full-week coverage', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $otherId = weeklyStockRecord($this->otherWorker, '2026-11-30');
    $inactive = weeklyStockWorker($this->zone, 'Former Worker', staff: 'inactive');
    $this->actingAs($this->supervisor);
    $this->patchJson(route('supervisor.weekly-stock.update', $otherId), $this->batchInput)->assertNotFound();
    $this->postJson(route('supervisor.weekly-stock.cancel', $otherId))->assertNotFound();
    foreach ([$this->otherWorker, $inactive] as $worker) {
        $this->patchJson(route('supervisor.weekly-stock.update', $stockId), [
            ...$this->batchInput, 'outside_worker_id' => $worker->user_id, 'zone_id' => $this->zone,
        ])->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    }
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(['effective_to' => '2026-12-09']);
    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), [
        ...$this->batchInput, 'week_start_date' => '2026-12-07',
    ])->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id, 'planned_quantity' => 5]);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $otherId, 'status' => 'planned']);
});

test('cancellation preserves the batch and rejects repeat cancellation and stale edits', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-23', 23);
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.manageable', true));
    $this->post(route('supervisor.weekly-stock.cancel', $stockId), ['status' => 'completed', 'planned_quantity' => 100])
        ->assertSessionHasNoErrors()->assertRedirect(route('supervisor.weekly-stock.index'));
    $this->postJson(route('supervisor.weekly-stock.cancel', $stockId))
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.stock_id', $stockId)
            ->where('batches.data.0.status', 'cancelled')->where('batches.data.0.manageable', false));
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseHas('iomdms.stocks', [
        'stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id,
        'week_start_date' => '2026-11-23', 'planned_quantity' => 23, 'status' => 'cancelled',
    ]);
});

test('edit and cancellation recheck status and StockItems after listing', function (string $status) {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.manageable', true));

    if ($status === 'planned') {
        $type = NetType::query()->create(['type_name' => 'Allocated Fixture', 'unit_mfg_price' => '125.50']);
        $item = ['stock_id' => $stockId, 'net_type_id' => $type->net_type_id, 'unique_net_no' => 'ALREADY-ALLOCATED', 'applied_unit_price' => '95.00'];
        DB::table('iomdms.stock_items')->insert($item);
    } else {
        DB::table('iomdms.stocks')->where('stock_id', $stockId)->update(['status' => $status]);
    }

    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->postJson(route('supervisor.weekly-stock.cancel', $stockId))
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('batches.data.0.manageable', false));
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'planned_quantity' => 5, 'status' => $status]);
    if (isset($item)) {
        $this->assertDatabaseHas('iomdms.stock_items', $item);
    }
})->with(['in progress' => 'in_progress', 'completed' => 'completed', 'cancelled' => 'cancelled', 'planned with items' => 'planned']);

test('mutation endpoints recheck revoked access and reject non-Supervisors', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $editUrl = route('supervisor.weekly-stock.update', $stockId);
    $cancelUrl = route('supervisor.weekly-stock.cancel', $stockId);
    $this->patch($editUrl, $this->batchInput)->assertRedirect(route('login'));
    $this->post($cancelUrl)->assertRedirect(route('login'));
    $this->actingAs($this->manager)->patchJson($editUrl, $this->batchInput)->assertForbidden();
    $this->postJson($cancelUrl)->assertForbidden();
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))->assertOk();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(assignmentTestCancellation());
    $this->patchJson($editUrl, $this->batchInput)->assertNotFound();
    $this->postJson($cancelUrl)->assertNotFound();
    $this->deleteJson($editUrl)->assertMethodNotAllowed();
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'status' => 'planned', 'planned_quantity' => 5]);
});

test('overlapping different zones fail closed for listing, creation and existing batch mutations', function () {
    legacyAssignmentConflicts();
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    weeklyStockRecord($this->otherWorker, '2026-11-30');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->has('batches.data', 1));
    weeklyStockAssignment($this->manager, $this->supervisor, $this->otherZone);

    $this->get(route('supervisor.weekly-stock.index', ['zone_id' => $this->zone]))
        ->assertInertia(fn (Assert $page) => $page->where('zone', null)->where('assignmentConflict', true)->has('workers', 0)->has('batches.data', 0));
    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => '2026-12-07'])
        ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), $this->batchInput)->assertNotFound();
    $this->postJson(route('supervisor.weekly-stock.cancel', $stockId))->assertNotFound();
    $this->assertDatabaseCount('iomdms.stocks', 2);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'status' => 'planned', 'planned_quantity' => 5]);
});

test('historical assignments and future reassignment grant access only when effective', function () {
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(['effective_to' => '2026-12-06']);
    DB::table('iomdms.supervisor_zone_assignments')->where('supervisor_id', $this->otherSupervisor->user_id)->update(['effective_to' => '2026-12-06']);
    weeklyStockAssignment($this->manager, $this->supervisor, $this->otherZone, '2026-12-07');
    $north = weeklyStockRecord($this->worker, '2026-11-30');
    $south = weeklyStockRecord($this->otherWorker, '2026-11-30');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->has('batches.data', 1)->where('batches.data.0.stock_id', $north));
    $this->postJson(route('supervisor.weekly-stock.store'), [
        ...$this->batchInput, 'outside_worker_id' => $this->otherWorker->user_id, 'week_start_date' => '2026-12-07',
    ])->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', Stock::BUSINESS_TIMEZONE));
    $this->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'South Zone')->has('batches.data', 1)->where('batches.data.0.stock_id', $south));
    $this->postJson(route('supervisor.weekly-stock.cancel', $north))->assertNotFound();
    $this->postJson(route('supervisor.weekly-stock.store'), [
        ...$this->batchInput, 'outside_worker_id' => $this->otherWorker->user_id, 'week_start_date' => '2026-12-07',
    ])->assertRedirect(route('supervisor.weekly-stock.index'));
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $north, 'status' => 'planned']);
});

test('multiple assignment rows for one current zone still resolve one zone', function () {
    legacyAssignmentConflicts();
    weeklyStockAssignment($this->manager, $this->supervisor, $this->zone, '2026-12-01');
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->has('workers', 1));
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
});

test('the worker and week pair allows other workers and other weeks', function () {
    $other = weeklyStockWorker($this->zone, 'Second Worker');
    $this->actingAs($this->supervisor);
    foreach ([$this->batchInput, [...$this->batchInput, 'outside_worker_id' => $other->user_id], [...$this->batchInput, 'week_start_date' => '2026-12-07']] as $payload) {
        $this->postJson(route('supervisor.weekly-stock.store'), $payload)->assertRedirect(route('supervisor.weekly-stock.index'));
    }
    $this->assertDatabaseCount('iomdms.stocks', 3);
});

test('editing excludes itself and rejects changes to an occupied worker and week', function () {
    $other = weeklyStockWorker($this->zone, 'Second Worker');
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    weeklyStockRecord($other, '2026-12-07', status: 'completed');
    $url = route('supervisor.weekly-stock.update', $stockId);
    $this->actingAs($this->supervisor)->patchJson($url, $this->batchInput)->assertRedirect(route('supervisor.weekly-stock.index'));
    $this->patchJson($url, [...$this->batchInput, 'outside_worker_id' => $other->user_id, 'week_start_date' => '2026-12-07', 'planned_quantity' => 20])
        ->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
    $this->assertDatabaseHas('iomdms.stocks', [
        'stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id, 'week_start_date' => '2026-11-30', 'planned_quantity' => 12, 'status' => 'planned',
    ]);
});

test('confirming cancellation permits a replacement for the same worker and week', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30', 23);
    $this->actingAs($this->supervisor)->postJson(route('supervisor.weekly-stock.cancel', $stockId))
        ->assertRedirect(route('supervisor.weekly-stock.index'));
    $this->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertRedirect(route('supervisor.weekly-stock.index'));

    $this->assertDatabaseCount('iomdms.stocks', 2);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id, 'week_start_date' => '2026-11-30', 'planned_quantity' => 23, 'status' => 'cancelled']);
    $this->assertDatabaseHas('iomdms.stocks', ['outside_worker_id' => $this->worker->user_id, 'week_start_date' => '2026-11-30', 'planned_quantity' => 12, 'status' => 'planned']);
});

test('a PostgreSQL collision after the application check becomes a week error', function (string $method) {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $verb = $method === 'POST' ? 'insert into' : 'update';
    $collisionInjected = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($verb, &$collisionInjected): void {
        if ($collisionInjected || ! str_starts_with($sql, $verb.' "iomdms"."stocks"')) {
            return;
        }
        $collisionInjected = true;
        weeklyStockRecord($this->worker, '2026-12-07');
    });

    $endpoint = $method === 'POST' ? route('supervisor.weekly-stock.store') : route('supervisor.weekly-stock.update', $stockId);
    $this->actingAs($this->supervisor)->json($method, $endpoint, [...$this->batchInput, 'week_start_date' => '2026-12-07'])
        ->assertUnprocessable()->assertJsonPath('errors.week_start_date.0', 'This worker already has a stock for the selected week.');
    expect($collisionInjected)->toBeTrue();
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'week_start_date' => '2026-11-30', 'planned_quantity' => 5]);
})->with(['create' => 'POST', 'edit' => 'PATCH']);

test('an unrelated uniqueness violation propagates without a duplicate week error', function () {
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $collisionInjected = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($stockId, &$collisionInjected): void {
        if ($collisionInjected || ! str_starts_with($sql, 'insert into "iomdms"."stocks"')) {
            return;
        }
        $collisionInjected = true;
        DB::table('iomdms.stocks')->insert([
            'stock_id' => $stockId, 'outside_worker_id' => $this->worker->user_id,
            'week_start_date' => '2026-12-14', 'planned_quantity' => 5, 'status' => 'planned',
        ]);
    });
    $this->withoutExceptionHandling()->actingAs($this->supervisor);
    expect(fn () => $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => '2026-12-07']))
        ->toThrow(UniqueConstraintViolationException::class, 'stocks_pkey');
    $this->assertDatabaseCount('iomdms.stocks', 1);
});

test('PostgreSQL rejects raw duplicate inserts and moves while retaining cancelled history', function () {
    weeklyStockRecord($this->worker, '2026-11-30');
    weeklyStockRecord($this->worker, '2026-11-30', status: 'cancelled');
    $other = weeklyStockRecord($this->worker, '2026-12-07');
    expect(fn () => DB::transaction(fn () => weeklyStockRecord($this->worker, '2026-11-30', status: 'completed')))
        ->toThrow(UniqueConstraintViolationException::class, 'uq_stocks_worker_week_active');
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stocks')->where('stock_id', $other)->update(['week_start_date' => '2026-11-30'])))
        ->toThrow(UniqueConstraintViolationException::class, 'uq_stocks_worker_week_active');
    $this->assertDatabaseCount('iomdms.stocks', 3);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $other, 'week_start_date' => '2026-12-07']);
});

test('the weekly stock migration supports fresh and pre-index schemas and preserves stocks and foreign keys', function (bool $legacy) {
    $migration = require database_path('migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php');
    weeklyStockRecord($this->worker, '2026-11-30');
    weeklyStockRecord($this->worker, '2026-11-30', status: 'cancelled');

    if ($legacy) {
        $migration->down();
    } else {
        expect(DB::scalar("SELECT to_regclass('iomdms.uq_stocks_worker_week_active')"))->not->toBeNull();
    }
    $before = DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toArray();
    $foreignKeys = DB::table('pg_constraint')->whereRaw("contype = 'f' AND (conrelid = 'iomdms.stocks'::regclass OR confrelid = 'iomdms.stocks'::regclass)")
        ->orderBy('oid')->selectRaw('oid, pg_get_constraintdef(oid) AS definition');

    $beforeKeys = $foreignKeys->get()->toArray();
    $migration->up();
    $migration->up();

    expect(DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toArray())->toEqual($before)
        ->and($foreignKeys->get()->toArray())->toEqual($beforeKeys)
        ->and(DB::scalar("SELECT to_regclass('iomdms.idx_stocks_worker_week')"))->not->toBeNull();
    expect(fn () => DB::transaction(fn () => weeklyStockRecord($this->worker, '2026-11-30')))
        ->toThrow(UniqueConstraintViolationException::class, 'uq_stocks_worker_week_active');
})->with(['fresh' => false, 'legacy' => true]);

test('the migration reports duplicate worker and week groups without changing rows', function () {
    $migration = require database_path('migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php');
    $migration->down();
    weeklyStockRecord($this->worker, '2026-11-30', status: 'planned');
    weeklyStockRecord($this->worker, '2026-11-30', status: 'completed');
    weeklyStockRecord($this->worker, '2026-11-30', status: 'cancelled');
    $before = DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toArray();

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, '"outside_worker_id":"'.$this->worker->user_id.'","week_start_date":"2026-11-30","duplicate_count":2');
    expect(DB::table('iomdms.stocks')->orderBy('stock_id')->get()->toArray())->toEqual($before)
        ->and(DB::scalar("SELECT to_regclass('iomdms.uq_stocks_worker_week_active')"))->toBeNull();
});

test('the migration rejects a same-name index with the wrong predicate', function () {
    $migration = require database_path('migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php');
    $migration->down();
    DB::statement("CREATE UNIQUE INDEX uq_stocks_worker_week_active ON iomdms.stocks (outside_worker_id, week_start_date) WHERE status = 'planned'");

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'does not match the required partial unique index');
});

test('a zone shared by two otherwise singly assigned Supervisors blocks both from viewing or mutating Stocks', function () {
    legacyAssignmentConflicts();
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    DB::table('iomdms.supervisor_zone_assignments')->where('supervisor_id', $this->otherSupervisor->user_id)
        ->update(['effective_to' => '2026-12-04']);
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->where('batches.data.0.stock_id', $stockId));
    weeklyStockAssignment($this->manager, $this->otherSupervisor, $this->zone, '2026-12-05');

    foreach ([$this->supervisor, $this->otherSupervisor] as $supervisor) {
        $this->actingAs($supervisor)->get(route('supervisor.weekly-stock.index'))
            ->assertInertia(fn (Assert $page) => $page->where('zone', null)->where('assignmentConflict', true)->has('workers', 0)->has('batches.data', 0));
        $this->getJson(route('supervisor.weekly-stock.index', ['outside_worker_id' => $this->worker->user_id]))->assertNotFound();
        $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => '2026-12-07'])
            ->assertUnprocessable()->assertJsonValidationErrors('outside_worker_id');
        $this->patchJson(route('supervisor.weekly-stock.update', $stockId), $this->batchInput)->assertNotFound();
        $this->postJson(route('supervisor.weekly-stock.cancel', $stockId))->assertNotFound();
    }

    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'status' => 'planned', 'planned_quantity' => 5]);
});

test('create and edit reject either assignment conflict in the selected week', function (bool $sharedZone, string $date) {
    legacyAssignmentConflicts();
    $stockId = weeklyStockRecord($this->worker, '2026-11-30');
    $assignment = weeklyStockAssignment(
        $this->manager,
        $sharedZone ? $this->otherSupervisor : $this->supervisor,
        $sharedZone ? $this->zone : $this->otherZone,
        $date,
    );
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $assignment)->update(['effective_to' => $date]);

    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->where('assignmentConflict', false)
            ->where('batches.data.0.stock_id', $stockId));
    $target = [...$this->batchInput, 'week_start_date' => '2026-12-07'];
    $this->postJson(route('supervisor.weekly-stock.store'), $target)
        ->assertUnprocessable()->assertJsonPath('errors.week_start_date.0', 'Zone assignments overlap during this production week. Contact a Manager to resolve the conflict.');
    $this->patchJson(route('supervisor.weekly-stock.update', $stockId), $target)
        ->assertUnprocessable()->assertJsonValidationErrors('week_start_date');
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'week_start_date' => '2026-11-30', 'planned_quantity' => 5]);
    $this->assertDatabaseCount('iomdms.stocks', 1);
    $this->postJson(route('supervisor.weekly-stock.store'), [...$target, 'week_start_date' => '2026-12-14'])
        ->assertRedirect(route('supervisor.weekly-stock.index'));
})->with([
    'another Supervisor on the first day' => [true, '2026-12-07'],
    'another Supervisor on the last day' => [true, '2026-12-13'],
    'a different zone for the same Supervisor' => [false, '2026-12-10'],
]);

test('historical and non-overlapping future assignments do not cause false conflicts for the selected week', function () {
    legacyAssignmentConflicts();
    $historical = weeklyStockAssignment($this->manager, $this->otherSupervisor, $this->zone, '2026-11-16');
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $historical)->update(['effective_to' => '2026-11-29']);
    $scheduled = weeklyStockAssignment($this->manager, $this->otherSupervisor, $this->zone, '2026-12-14');
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $scheduled)->update(assignmentTestReactivation());

    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->where('assignmentConflict', false)->has('workers', 1));
    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => '2026-12-07'])
        ->assertRedirect(route('supervisor.weekly-stock.index'));
});

test('a zone can pass to another Supervisor on the Monday after the prior assignment ends', function () {
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(['effective_to' => '2026-12-06']);
    DB::table('iomdms.supervisor_zone_assignments')->where('supervisor_id', $this->otherSupervisor->user_id)->update(['effective_to' => '2026-12-06']);
    weeklyStockAssignment($this->manager, $this->otherSupervisor, $this->zone, '2026-12-07');

    $this->actingAs($this->supervisor)->postJson(route('supervisor.weekly-stock.store'), $this->batchInput)
        ->assertRedirect(route('supervisor.weekly-stock.index'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', Stock::BUSINESS_TIMEZONE));
    $this->actingAs($this->otherSupervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', 'North Zone')->where('assignmentConflict', false)->has('batches.data', 1));
    $this->postJson(route('supervisor.weekly-stock.store'), [...$this->batchInput, 'week_start_date' => '2026-12-07'])
        ->assertRedirect(route('supervisor.weekly-stock.index'));
    $this->actingAs($this->supervisor)->get(route('supervisor.weekly-stock.index'))
        ->assertInertia(fn (Assert $page) => $page->where('zone', null)->where('assignmentConflict', false)->has('batches.data', 0));
});

test('listing retains one view when an assignment change commits after authorization', function (bool $revoked) {
    $default = DB::getDefaultConnection();
    $config = DB::connection()->getConfig();
    unset($config['name']);
    $writer = DB::connectUsing('weekly_stock_snapshot_writer', $config);
    $reader = DB::connectUsing('weekly_stock_snapshot_reader', $config);
    $fixture = null;
    $lateWorkerId = null;

    try {
        foreach ([$reader, $writer] as $connection) {
            expect($connection->scalar('SELECT current_database()'))->toBe('iomdms_test');
        }
        expect($reader->scalar('SELECT pg_backend_pid()'))->not->toBe($writer->scalar('SELECT pg_backend_pid()'));

        DB::setDefaultConnection($writer->getName());
        $fixture = $writer->transaction(function (): array {
            $manager = weeklyStockStaff(UserRole::Manager, 'Snapshot Manager');
            $supervisor = weeklyStockStaff(UserRole::Supervisor, 'Snapshot Supervisor');
            $other = weeklyStockStaff(UserRole::Supervisor, 'Competing Supervisor');
            DB::table('iomdms.managers')->insert(['user_id' => $manager->user_id]);
            DB::table('iomdms.supervisors')->insert([['user_id' => $supervisor->user_id], ['user_id' => $other->user_id]]);
            $originalZone = (string) Str::uuid();
            $destinationZone = (string) Str::uuid();
            DB::table('iomdms.zones')->insert([
                ['zone_id' => $originalZone, 'zone_name' => 'Snapshot Zone', 'delivery_day' => 1],
                ['zone_id' => $destinationZone, 'zone_name' => 'Destination Zone', 'delivery_day' => 2],
            ]);
            $originalWorker = weeklyStockWorker($originalZone, 'Snapshot Worker');
            $destinationWorker = weeklyStockWorker($destinationZone, 'Destination Worker');
            $assignmentId = weeklyStockAssignment($manager, $supervisor, $originalZone);
            $monday = CarbonImmutable::parse('2026-11-30');
            foreach (range(0, 20) as $weeksAgo) {
                $oldestStock = weeklyStockRecord($originalWorker, $monday->subWeeks($weeksAgo)->toDateString());
            }
            $destinationStock = weeklyStockRecord($destinationWorker, '2026-11-30');

            return compact('manager', 'supervisor', 'other', 'originalZone', 'destinationZone', 'originalWorker', 'destinationWorker', 'assignmentId', 'oldestStock', 'destinationStock');
        });

        DB::setDefaultConnection($reader->getName());
        $authorizationQueried = false;
        $changeCommitted = false;
        $lateStock = null;
        $transactionSettings = null;
        $reader->beforeExecuting(function (string $sql) use ($reader, $writer, $fixture, $revoked, &$authorizationQueried, &$changeCommitted, &$lateWorkerId, &$lateStock, &$transactionSettings): void {
            if (str_contains($sql, 'as "candidate"')) {
                $authorizationQueried = true;
            }
            if (! $authorizationQueried || $changeCommitted || ! str_contains($sql, 'from "iomdms"."outside_workers" as "worker"')) {
                return;
            }
            $changeCommitted = true;
            $transactionSettings = [$reader->scalar('SHOW transaction_isolation'), $reader->scalar('SHOW transaction_read_only')];

            DB::setDefaultConnection($writer->getName());
            try {
                [$lateWorkerId, $lateStock] = $writer->transaction(function () use ($fixture, $revoked): array {
                    if ($revoked) {
                        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignmentId'])->update(assignmentTestCancellation());
                    } else {
                        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $fixture['assignmentId'])
                            ->update(['zone_id' => $fixture['destinationZone']]);
                    }

                    $lateWorker = weeklyStockWorker($fixture['originalZone'], 'Post-snapshot Worker');
                    $lateStock = weeklyStockRecord($fixture['originalWorker'], '2026-07-06');

                    return [$lateWorker->user_id, $lateStock];
                });
            } finally {
                DB::setDefaultConnection($reader->getName());
            }
        });

        $indexUrl = route('supervisor.weekly-stock.index');
        $pageUrl = route('supervisor.weekly-stock.index', ['outside_worker_id' => $fixture['originalWorker']->user_id, 'page' => 2]);
        $this->actingAs($fixture['supervisor'])->get($pageUrl)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('zone', 'Snapshot Zone')->where('assignmentConflict', false)
                ->has('workers', 1)->where('workers.0.user_id', $fixture['originalWorker']->user_id)
                ->where('filters.outside_worker_id', $fixture['originalWorker']->user_id)
                ->where('batches.total', 21)->where('batches.current_page', 2)->where('batches.last_page', 2)
                ->has('batches.data', 1)->where('batches.data.0.stock_id', $fixture['oldestStock']));

        expect($changeCommitted)->toBeTrue();
        expect($transactionSettings)->toBe(['repeatable read', 'on']);
        expect($writer->table('iomdms.stocks')->where('stock_id', $lateStock)->exists())->toBeTrue();
        expect($writer->table('iomdms.outside_workers')->where('user_id', $lateWorkerId)->exists())->toBeTrue();
        $this->get($pageUrl)->assertNotFound();

        $this->get($indexUrl)->assertOk()->assertInertia(function (Assert $page) use ($fixture, $revoked): void {
            $page->where('assignmentConflict', false);
            if ($revoked) {
                $page->where('zone', null)->has('workers', 0)->has('batches.data', 0)->where('batches.total', 0);
            } else {
                $page->where('zone', 'Destination Zone')->has('workers', 1)->where('workers.0.user_id', $fixture['destinationWorker']->user_id)
                    ->has('batches.data', 1)->where('batches.data.0.stock_id', $fixture['destinationStock'])->where('batches.total', 1);
            }
        });
    } finally {
        DB::setDefaultConnection($default);
        try {
            if ($fixture !== null) {
                $writer->transaction(function () use ($writer, $fixture, $lateWorkerId): void {
                    $workers = [$fixture['originalWorker']->user_id, $fixture['destinationWorker']->user_id];
                    $writer->table('iomdms.stocks')->whereIn('outside_worker_id', $workers)->delete();
                    $writer->table('iomdms.supervisor_zone_assignments')->whereIn('supervisor_id', [$fixture['supervisor']->user_id, $fixture['other']->user_id])->delete();
                    $writer->table('iomdms.system_users')->whereIn('user_id', array_filter([
                        ...$workers, $lateWorkerId, $fixture['supervisor']->user_id, $fixture['other']->user_id, $fixture['manager']->user_id,
                    ]))->delete();
                    $writer->table('iomdms.zones')->whereIn('zone_id', [$fixture['originalZone'], $fixture['destinationZone']])->delete();
                });
            }
        } finally {
            DB::purge($reader->getName());
            DB::purge($writer->getName());
        }
    }
})->with(['reassignment' => false, 'cancellation' => true]);
