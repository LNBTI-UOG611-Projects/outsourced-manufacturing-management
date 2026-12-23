<?php

use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/ManufacturingVerificationFixtures.php';
require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00', Stock::BUSINESS_TIMEZONE));
});
afterEach(fn () => CarbonImmutable::setTestNow());

test('history scopes item counts and production details to the Supervisor current zone', function () {
    $home = verificationFixture();
    $other = verificationFixture();
    verificationTransfer($home);
    DB::table('iomdms.stock_items')->where('item_id', $home['item'])->update(['unique_net_no' => 'NET-000810']);
    $home['stock']->forceFill(['week_start_date' => '2026-11-30'])->save();
    $this->actingAs($home['supervisor'])->get(route('supervisor.stock-history.index', ['week' => '2026-11-30', 'net' => '000810', 'custody' => 'with_company']))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->where('results.total', 1)->where('results.data.0.item_id', $home['item'])->has('zones', 0));
    $this->get(route('supervisor.stock-history.index', ['stock' => $other['stock']->getKey()]))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->where('results.total', 0));
    $this->get(route('supervisor.stock-history.index', ['zone' => $other['zone']]))->assertNotFound();
    $this->get(route('supervisor.production-items.show', $other['item']))->assertNotFound();
    $this->actingAs($home['manager'])->get(route('manager.stock-history.index'))->assertInertia(fn (Assert $p) => $p->where('results.total', 2)->has('zones', 2));
    $this->get(route('manager.stock-history.index', ['zone' => $other['zone']]))->assertInertia(fn (Assert $p) => $p->where('results.total', 1)->where('results.data.0.item_id', $other['item']));
    $this->get(route('manager.production-items.show', ['itemId' => $home['item'], 'history_query' => 'net=NET-000810']))
        ->assertInertia(fn (Assert $p) => $p->where('canMutate', false)->where('historyQuery', 'net=NET-000810')
            ->where('transfers.total', 3)->where('transfers.data.2.evidence', 'legacy')->where('transfers.data.2.snapshot', null)
            ->where('transfers.data.2.actor', null)->where('transfers.data.2.direction', 'driver_to_company'));
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $this->assertDatabaseCount('iomdms.payments', 0);
});

test('history validates filters and office role eligibility', function () {
    legacyAssignmentConflicts();
    $f = verificationFixture();
    foreach ([
        ['week' => '2026-12-08'], ['from' => '2026-12-10', 'to' => '2026-12-08'], ['stock' => 'bogus'],
        ['outcome' => 'not_attempted'], ['status' => 'invented'], ['custody' => 'invented'], ['page' => 1000001], ['net' => str_repeat('n', 121)],
    ] as $filters) {
        $this->actingAs($f['supervisor'])->get(route('supervisor.stock-history.index', $filters))->assertNotFound();
    }
    $this->actingAs($f['worker'])->get(route('supervisor.stock-history.index'))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('manager.stock-history.index'))->assertForbidden();
    $f['manager']->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($f['manager'])->get(route('manager.stock-history.index'))->assertRedirect(route('verification.notice'));
    DB::table('iomdms.company_staff')->where('user_id', $f['supervisor']->user_id)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
    $this->actingAs($f['supervisor'])->get(route('supervisor.stock-history.index'))->assertRedirect(route('onboarding.show'));
    DB::table('iomdms.company_staff')->where('user_id', $f['supervisor']->user_id)->update(['onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    $other = verificationFixture();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $other['assignment'])->update(['supervisor_id' => $f['supervisor']->user_id]);
    $this->get(route('supervisor.stock-history.index'))->assertForbidden();
    DB::table('iomdms.supervisor_zone_assignments')->whereIn('assignment_id', [$f['assignment'], $other['assignment']])->update(assignmentTestCancellation());
    $this->get(route('supervisor.stock-history.index'))->assertForbidden();
});

test('historical filters match the same attempted item event and preserve deterministic paging', function () {
    $f = routeDeliveryFixture(24);
    $header = fn (string $type, string $status, string $at, ?string $visit) => DB::table('iomdms.stock_handovers')->insertGetId([
        'protocol_version' => 0,
        'stock_id' => $f['stock']->getKey(), 'route_assignment_id' => $f['journey'], 'route_stop_visit_id' => $visit,
        'type' => $type, 'status' => $status, 'handover_date' => $at,
        'from_user_id' => $type === 'company_to_driver' ? $f['manager']->user_id : $f['driver']->user_id,
        'to_user_id' => $type === 'company_to_driver' ? $f['driver']->user_id : $f['worker']->user_id,
    ], 'handover_id');
    $dispatch = $header('company_to_driver', 'completed', '2026-12-07T07:10:00+05:30', null);
    $visit = DB::table('iomdms.route_stop_visits')->insertGetId([
        'route_assignment_id' => $f['journey'], 'route_id' => $f['route'], 'route_stop_id' => $f['stop'],
        'status' => 'arrived', 'arrived_at' => '2026-12-07T07:15:00+05:30',
    ], 'visit_id');
    $failed = $header('driver_to_worker', 'failed', '2026-12-07T07:20:00+05:30', $visit);
    DB::table('iomdms.stock_handover_items')->insert(array_map(fn ($id) => [
        'handover_id' => $dispatch, 'stock_item_id' => $id, 'outcome' => 'transferred',
    ], $f['items']));
    DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $failed, 'stock_item_id' => $f['items'][0], 'outcome' => 'not_transferred']);
    $this->actingAs($f['supervisor']);
    $endpoint = fn (array $q) => route('supervisor.stock-history.index', $q);
    $this->get($endpoint(['direction' => 'company_to_driver', 'outcome' => 'not_transferred']))->assertInertia(fn (Assert $p) => $p->where('results.total', 0));
    $this->get($endpoint(['direction' => 'driver_to_worker', 'outcome' => 'not_transferred', 'from' => '2026-12-07', 'to' => '2026-12-07',
        'driver' => $f['driver']->name, 'assignment' => $f['journey'], 'worker' => $f['worker']->name, 'status' => 'planned']))
        ->assertInertia(fn (Assert $p) => $p->where('results.total', 1)->where('results.data.0.item_id', $f['items'][0]));
    $scope = ['custody' => 'with_driver', 'discrepancy' => 'none', 'stock' => $f['stock']->getKey()];
    $this->get($endpoint($scope))->assertInertia(fn (Assert $p) => $p->where('results.total', 24)->has('results.data', 20)
        ->where('results.next_page_url', fn (string $url) => str_contains($url, 'custody=with_driver') && str_contains($url, 'page=2')));
    $ordered = $f['items'];
    sort($ordered);
    $this->get($endpoint($scope + ['page' => 2]))->assertInertia(fn (Assert $p) => $p->where('results.total', 24)->has('results.data', 4)->where('results.data.0.item_id', $ordered[20]));
});

test('item transfers are paginated beyond twenty attempts and raw or malformed audit evidence is withheld', function () {
    $f = routeDeliveryFixture(2);
    $item = $f['items'][0];
    $visit = DB::table('iomdms.route_stop_visits')->insertGetId([
        'route_assignment_id' => $f['journey'], 'route_id' => $f['route'], 'route_stop_id' => $f['stop'],
        'status' => 'arrived', 'arrived_at' => '2026-12-07T07:15:00+05:30',
    ], 'visit_id');
    for ($i = 0; $i < 22; $i++) {
        $at = CarbonImmutable::parse('2026-12-07 07:30', Stock::BUSINESS_TIMEZONE)->addSeconds($i)->toIso8601String();
        $id = DB::table('iomdms.stock_handovers')->insertGetId([
            'protocol_version' => 0,
            'stock_id' => $f['stock']->getKey(), 'route_assignment_id' => $f['journey'], 'route_stop_visit_id' => $visit,
            'from_user_id' => $f['driver']->user_id, 'to_user_id' => $f['worker']->user_id,
            'type' => 'driver_to_worker', 'status' => 'failed', 'handover_date' => $at,
        ], 'handover_id');
        DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $id, 'stock_item_id' => $item, 'outcome' => 'not_transferred']);
        if ($i === 21) {
            DB::table('iomdms.audit_logs')->insert(['action' => 'stock_driver_to_worker', 'entity_type' => 'stock_handover', 'entity_id' => $id,
                'actor_user_id' => $f['manager']->user_id, 'timestamp' => $at,
                'new_values' => json_encode(['operation' => 'delivery', 'reason' => 'Unverified operational text', 'private' => 'unrelated field'], JSON_THROW_ON_ERROR)]);
        }
    }
    $this->actingAs($f['supervisor'])->get(route('supervisor.production-items.show', $item))
        ->assertInertia(fn (Assert $p) => $p->where('transfers.total', 22)->has('transfers.data', 20)->where('transfers.data.0.evidence', 'legacy'));
    $this->get(route('supervisor.production-items.show', ['itemId' => $item, 'transfer_page' => 2]))
        ->assertInertia(fn (Assert $p) => $p->has('transfers.data', 2)->where('transfers.data.1.evidence', 'needs_review')
            ->where('transfers.data.1.reason', null)->where('transfers.data.1.actor', null)->missing('transfers.data.1.private'));
    $this->get(route('supervisor.production-items.show', $f['items'][1]))
        ->assertInertia(fn (Assert $p) => $p->where('transfers.total', 0));
});
