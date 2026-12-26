<?php

use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/ManufacturingVerificationFixtures.php';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00', Stock::BUSINESS_TIMEZONE));
    config(['manufacturing.verification' => true]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function verifyNet(string $item): string
{
    return route('supervisor.production-items.verify', $item);
}

function verificationItem(string $id): stdClass
{
    return DB::table('iomdms.stock_items')->where('item_id', $id)->firstOrFail();
}

test('collection and return require independent receiver proof even when legacy custody says Company', function (string $missing) {
    $f = verificationFixture();
    verificationTransfer($f, 'returned', $missing === 'collection' ? ['protocol_version' => 0] : [], $missing === 'Company receipt' ? ['receiver_confirmed_by' => null] : []);
    $this->actingAs($f['supervisor'])->postJson(verifyNet($f['item']), ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('verification');
    expect(verificationItem($f['item'])->status)->toBe('completed')->and(verificationItem($f['item'])->verified_at)->toBeNull();
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
})->with(['collection', 'Company receipt']);

test('a Supervisor verifies an earlier week net with complete custody and preserves the original item and parent', function () {
    $f = verificationFixture();
    $f['stock']->forceFill(['week_start_date' => '2026-11-23'])->save();
    verificationTransfer($f);
    $original = (array) verificationItem($f['item']);
    $this->actingAs($f['supervisor'])->postJson(verifyNet($f['item']), ['confirmed' => true])->assertOk()->assertJson(['saved' => true]);
    $verified = (array) verificationItem($f['item']);
    expect($verified['status'])->toBe('verified')
        ->and($verified['verified_by'])->toBe($f['supervisor']->user_id)
        ->and(CarbonImmutable::parse($verified['verified_at'])->equalTo(now()))->toBeTrue()
        ->and(array_diff_key($verified, array_flip(['status', 'verified_at', 'verified_by'])))
        ->toBe(array_diff_key($original, array_flip(['status', 'verified_at', 'verified_by'])))
        ->and($f['stock']->fresh()->status->value)->toBe('completed');
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertOk()->assertJson(['saved' => false]);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'stock_item_verified', 'entity_id' => $f['item'], 'actor_user_id' => $f['supervisor']->user_id]);
});

test('custody evidence must be complete current and chronological', function (string $scenario) {
    $f = verificationFixture();
    match ($scenario) {
        'missing delivery' => null,
        'missing collection' => verificationTransfer($f, 'delivery'),
        'missing receipt' => verificationTransfer($f, 'collection'),
        'early collection' => verificationTransfer($f, 'returned', ['handover_date' => '2026-12-07T07:35:00+05:30']),
        'late return' => verificationTransfer($f, 'returned', [], ['handover_date' => '2026-12-07T16:00:00+05:30']),
        'wrong worker' => verificationTransfer($f, 'returned', ['from_user_id' => workerManufacturingFixture()['worker']->user_id]),
        'wrong stock' => verificationTransfer($f, 'returned', ['stock_id' => workerManufacturingFixture()['stock']->getKey()]),
        'failed receipt' => verificationTransfer($f, 'returned', [], ['status' => 'failed']),
        'invalid recipient' => verificationTransfer($f, 'returned', [], ['to_user_id' => User::factory()->create(['role' => UserRole::Manager])->user_id]),
        'same collection and receipt time' => verificationTransfer($f, 'returned', [], ['handover_date' => '2026-12-07T08:00:00+05:30']),
    };
    $this->actingAs($f['supervisor'])->postJson(verifyNet($f['item']), ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('verification');
    expect(verificationItem($f['item'])->status)->toBe('completed');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['missing delivery', 'missing collection', 'missing receipt', 'early collection', 'late return', 'wrong worker', 'wrong stock', 'failed receipt', 'invalid recipient', 'same collection and receipt time']);

test('a partial receipt applies only to transferred items', function () {
    $f = verificationFixture(2);
    $second = $f['items'][1];
    DB::table('iomdms.stock_items')->where('item_id', $second)->update([
        'status' => 'completed', 'progress_percent' => 100, 'completed_at' => '2026-12-07T07:45:00+05:30',
    ]);
    $f['stock']->forceFill(['status' => 'completed'])->save();
    $transport = workerManufacturingDelivery($f, array_fill_keys($f['items'], 'transferred'));
    workerManufacturingDelivery($f, array_fill_keys($f['items'], 'transferred'), [
        'protocol_version' => 1,
        'type' => 'worker_to_driver', 'from_user_id' => $f['worker']->user_id, 'to_user_id' => $transport['driver'],
    ], $transport, '2026-12-07T08:00:00+05:30');
    workerManufacturingDelivery($f, [$f['item'] => 'transferred', $second => 'not_transferred'], [
        'protocol_version' => 1,
        'type' => 'driver_to_company', 'route_stop_visit_id' => null, 'to_user_id' => $f['manager']->user_id, 'status' => 'partial',
    ], $transport, '2026-12-07T08:15:00+05:30');
    $this->actingAs($f['supervisor'])->postJson(verifyNet($second), ['confirmed' => true])->assertUnprocessable();
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertOk();
});

test('discrepancies are audited idempotent independent records and all outstanding issues block verification', function () {
    $f = verificationFixture();
    verificationTransfer($f);
    $this->actingAs($f['supervisor']);
    $report = route('supervisor.production-items.report', $f['item']);
    $one = verificationReportPayload('missing_item');
    $two = verificationReportPayload('manufacturing_defect', 'A second issue observed with the cord.');
    $this->postJson($report, $one)->assertOk()->assertJson(['saved' => true]);
    $this->postJson($report, $one)->assertOk()->assertJson(['saved' => false]);
    $this->postJson($report, [...$one, 'description' => 'Changed payload'])->assertUnprocessable();
    $this->postJson($report, $two)->assertOk();
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('verification');
    $resolve = fn (array $payload) => route('supervisor.production-items.resolve', [$f['item'], $payload['submission_id']]);
    $this->patchJson($resolve($one), ['resolution_note' => '   '])->assertUnprocessable();
    $note = ['resolution_note' => 'Matched the original manifest and physically checked the item.'];
    $this->patchJson($resolve($one), $note)->assertOk();
    $this->patchJson($resolve($one), $note)->assertOk()->assertJson(['saved' => false]);
    $this->patchJson($resolve($one), ['resolution_note' => 'A different decision'])->assertUnprocessable();
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertUnprocessable();
    $this->patchJson($resolve($two), $note)->assertOk();
    expect(verificationItem($f['item'])->status)->toBe('completed')
        ->and(verificationItem($f['item'])->monthly_earning_id)->toBeNull()
        ->and($f['stock']->fresh()->status->value)->toBe('completed');
    $this->assertDatabaseHas('iomdms.stock_item_discrepancies', [
        'discrepancy_id' => $one['submission_id'], 'status' => 'resolved', 'reported_by' => $f['supervisor']->user_id,
        'resolved_by' => $f['supervisor']->user_id, 'description' => $one['description'], 'resolution_note' => $note['resolution_note'],
    ]);
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertOk();
    $this->postJson($report, verificationReportPayload())->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.audit_logs', 5);
    $this->assertDatabaseCount('iomdms.monthly_earnings', 0);
});

test('invalid payload and manufacturing state are rejected', function () {
    $f = verificationFixture(2);
    verificationTransfer($f);
    $this->actingAs($f['supervisor']);
    $this->postJson(verifyNet($f['item']), ['confirmed' => false])->assertUnprocessable();
    $this->postJson(verifyNet($f['item']), ['confirmed' => true, 'verified_by' => $f['manager']->user_id])->assertUnprocessable();
    $this->postJson(verifyNet($f['items'][1]), ['confirmed' => true])->assertUnprocessable();
    $report = route('supervisor.production-items.report', $f['item']);
    $this->postJson($report, verificationReportPayload('bogus'))->assertUnprocessable()->assertJsonValidationErrors('category');
    $this->postJson($report, verificationReportPayload('missing_item', ''))->assertUnprocessable()->assertJsonValidationErrors('description');
    $this->postJson($report, verificationReportPayload('missing_item', str_repeat('x', 2001)))->assertUnprocessable()->assertJsonValidationErrors('description');
    $f['stock']->forceFill(['status' => 'cancelled'])->save();
    $this->postJson(verifyNet($f['item']), ['confirmed' => true])->assertUnprocessable();
});

test('mutation role feature flags and current zone are enforced', function () {
    $f = verificationFixture();
    $other = verificationFixture();
    $route = verifyNet($f['item']);
    $this->postJson($route, ['confirmed' => true])->assertUnauthorized();
    $this->actingAs($f['manager'])->postJson($route, ['confirmed' => true])->assertForbidden();
    $this->postJson(route('supervisor.production-items.report', $f['item']), verificationReportPayload())->assertForbidden();
    $this->actingAs($other['supervisor'])->postJson($route, ['confirmed' => true])->assertNotFound();
    $this->postJson(route('supervisor.production-items.report', $f['item']), verificationReportPayload())->assertNotFound();
    $this->patchJson(route('supervisor.production-items.resolve', [$f['item'], verificationReportPayload()['submission_id']]), [
        'resolution_note' => 'Cross-zone attempt.',
    ])->assertNotFound();
    $this->actingAs($f['supervisor']);
    config(['manufacturing.verification' => false]);
    $this->postJson($route, ['confirmed' => true])->assertNotFound();
    config(['manufacturing.verification' => true]);
    $this->app->instance('env', 'production');
    try {
        $this->withSession(['_token' => 'verification-csrf-token'])->withHeader('X-CSRF-TOKEN', 'verification-csrf-token');
        $this->postJson($route, ['confirmed' => true])->assertNotFound();
    } finally {
        $this->app->instance('env', 'testing');
    }
});

test('ineligible Supervisors cannot verify or open discrepancies', function (string $condition) {
    $f = verificationFixture();
    $actor = $f['supervisor'];
    match ($condition) {
        'unverified' => $actor->forceFill(['email_verified_at' => null])->save(),
        'inactive account' => $actor->forceFill(['account_status' => 'deactivated'])->save(),
        'inactive staff' => DB::table('iomdms.company_staff')->where('user_id', $actor->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'missing profile' => $actor = User::factory()->create(['role' => UserRole::Supervisor]),
        'unassigned' => DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update(assignmentTestCancellation()),
    };
    $status = $condition === 'inactive account' ? 401 : 403;
    $this->actingAs($actor)->postJson(verifyNet($f['item']), ['confirmed' => true])->assertStatus($status);
    $this->postJson(route('supervisor.production-items.report', $f['item']), verificationReportPayload())->assertStatus($status);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['unverified', 'inactive account', 'inactive staff', 'missing profile', 'unassigned']);

test('the targeted migration upgrades an existing schema and preserves a populated Stock', function () {
    $f = verificationFixture();
    $before = (array) verificationItem($f['item']);
    DB::statement('DROP TABLE iomdms.stock_item_discrepancies');
    $migration = require database_path('migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php');
    $migration->up();
    $migration->up();
    expect((array) verificationItem($f['item']))->toBe($before);
    expect(DB::scalar("select count(*) from pg_tables where schemaname = 'iomdms'"))->toBe(36);
    $this->assertDatabaseHas('public.migrations', ['migration' => '2026_12_07_000000_create_stock_item_discrepancies_table']);
});

test('fresh schema enforces discrepancy requirements and referential integrity', function (string $scenario) {
    $f = verificationFixture();
    $report = verificationReportPayload();
    $row = ['discrepancy_id' => $report['submission_id'], 'stock_item_id' => $f['item'], 'reported_by' => $f['supervisor']->user_id,
        'category' => $report['category'], 'description' => $report['description'], 'reported_at' => '2026-12-07T09:00:00+05:30'];
    $overrides = match ($scenario) {
        'category' => ['category' => 'invalid'],
        'status' => ['status' => 'unknown'],
        'blank report' => ['description' => " \t\n"],
        'open resolution' => ['resolution_note' => 'Details are forbidden on an open issue.'],
        'missing resolution' => ['status' => 'resolved'],
        'early resolution' => ['status' => 'resolved', 'resolution_note' => 'Resolution', 'resolved_by' => $row['reported_by'], 'resolved_at' => '2026-12-06T09:00:00+05:30'],
        'invalid item' => ['stock_item_id' => $report['submission_id']],
        'invalid reporter' => ['reported_by' => $report['submission_id']],
    };
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.stock_item_discrepancies')->insert([...$row, ...$overrides])))
        ->toThrow(QueryException::class);
})->with(['category', 'status', 'blank report', 'open resolution', 'missing resolution', 'early resolution', 'invalid item', 'invalid reporter']);

describe('production monitoring', function () {
    beforeEach(fn () => DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));

    test('current Supervisor zone and Manager company totals use unfiltered genuine metrics', function () {
        $f = verificationFixture(3);
        $second = verificationFixture();
        verificationTransfer($f, 'collection');
        $empty = workerManufacturingHeader($f, '2026-11-30', false);
        $cancelled = workerManufacturingHeader($f, '2026-12-14', false);
        $cancelled->forceFill(['status' => 'cancelled', 'week_start_date' => '2026-12-07'])->save();
        DB::table('iomdms.net_types')->where('net_type_id', $f['net']->getKey())->update(['status' => 'discontinued']);
        $this->actingAs($f['supervisor'])->get(route('supervisor.dashboard', ['custody' => 'with_driver']))
            ->assertInertia(fn (Assert $p) => $p->component('supervisor/dashboard')->where('week', '2026-12-07')
                ->where('summary.planned', 3)->where('summary.allocated', 3)->where('summary.manufactured', 1)
                ->where('summary.remaining', 2)->where('summary.averageProgress', 33.33)
                ->where('summary.awaitingReturn', 1)->where('total', 1)->where('results.0.type_name', $f['net']->type_name));
        $this->get(route('supervisor.dashboard', ['zone' => $second['zone']]))->assertNotFound();
        $this->get(route('supervisor.dashboard', ['item_zone' => $second['zone']]))->assertNotFound();
        $this->get(route('supervisor.production-items.show', $second['item']))->assertNotFound();
        $this->get(route('supervisor.dashboard', ['week' => $empty->getRawOriginal('week_start_date')]))
            ->assertInertia(fn (Assert $p) => $p->where('summary.planned', 1)->where('summary.unallocated', 1)
                ->where('summary.allocated', 0)->where('summary.completionRate', null));
        $this->actingAs($f['manager'])->get(route('manager.dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('summary.allocated', 4)->where('summary.completionRate', 50)->has('zones', 2));
        $this->get(route('manager.dashboard', ['week' => '2026-12-07', 'item_zone' => $second['zone']]))
            ->assertInertia(fn (Assert $p) => $p->where('week', '2026-12-07')->where('zoneName', null)
                ->where('summary.allocated', 4)->where('total', 1)->where('results.0.item_id', $second['item'])->has('zoneOptions', 2));
        $this->get(route('manager.dashboard', ['zone' => $second['zone']]))
            ->assertInertia(fn (Assert $p) => $p->where('summary.allocated', 1)->where('results.0.item_id', $second['item'])->has('zones', 2));
        $this->get(route('manager.dashboard', ['zone' => $second['zone'], 'item_zone' => $f['zone']]))->assertNotFound();
        $this->get(route('manager.production-items.show', $f['item']))
            ->assertInertia(fn (Assert $p) => $p->where('canMutate', false)->where('custody.state', 'with_driver'));
    });

    test('search is bounded and discrepancies count records and affected items separately', function () {
        $f = verificationFixture(22);
        $f['stock']->forceFill(['planned_quantity' => 23])->save();
        $row = verificationItem($f['item']);
        for ($i = 0; $i < 2; $i++) {
            $payload = verificationReportPayload();
            DB::table('iomdms.stock_item_discrepancies')->insert([
                'discrepancy_id' => $payload['submission_id'], 'stock_item_id' => $f['item'], 'reported_by' => $f['supervisor']->user_id,
                'category' => $payload['category'], 'description' => $payload['description'], 'reported_at' => '2026-12-07T09:00:00+05:30',
            ]);
        }
        $this->actingAs($f['manager'])->get(route('manager.dashboard', ['page' => 2]))
            ->assertInertia(fn (Assert $p) => $p->where('total', 22)->has('results', 2)->where('summary.allocated', 22)
                ->where('summary.inconsistentBatches', 1)->where('summary.unallocated', 0)
                ->where('summary.openDiscrepancies', 2)->where('summary.affectedItems', 1));
        $this->get(route('manager.dashboard', ['search' => strtolower($row->unique_net_no), 'worker' => $f['worker']->name,
            'net_type' => $f['net']->type_name, 'status' => 'completed', 'discrepancy' => 'open']))
            ->assertInertia(fn (Assert $p) => $p->where('total', 1)->where('results.0.item_id', $f['item'])->where('summary.allocated', 22));
        $this->get(route('manager.dashboard', ['week' => '2026-12-14']))
            ->assertInertia(fn (Assert $p) => $p->where('summary.allocated', 0)->where('summary.averageProgress', null));
    });

    test('absent and conflicting assignments and invalid office profiles show no production data', function () {
        legacyAssignmentConflicts();
        $f = verificationFixture();
        $other = verificationFixture();
        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update(assignmentTestCancellation());
        $this->actingAs($f['supervisor'])->get(route('supervisor.dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('accessState', 'unassigned')->missing('results'));
        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $f['assignment'])->update([...assignmentTestReactivation(), 'zone_id' => $other['zone']]);
        $this->get(route('supervisor.dashboard'))->assertInertia(fn (Assert $p) => $p->where('accessState', 'conflict')->missing('results'));
        $this->actingAs($f['worker'])->get(route('manager.dashboard'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Driver]))->get(route('supervisor.dashboard'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Manager]))->get(route('manager.dashboard'))
            ->assertRedirect(route('onboarding.show'));
    });

    test('an existing database awaiting the targeted migration shows an unavailable state', function () {
        $f = verificationFixture();
        DB::statement('DROP TABLE iomdms.stock_item_discrepancies');
        $this->actingAs($f['supervisor'])->get(route('supervisor.dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('accessState', 'unavailable')->missing('results'));
        $this->get(route('supervisor.production-items.show', $f['item']))->assertServiceUnavailable();
    });
});
