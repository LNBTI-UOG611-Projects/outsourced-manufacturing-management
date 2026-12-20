<?php

use App\Accounts\AccountResponsibilities;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-19 09:00', Stock::BUSINESS_TIMEZONE));
    $this->manager = completedStaffTestUser('manager');
    $this->supervisor = completedStaffTestUser('supervisor');
    $this->actingAs($this->manager);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function managerZone(string $name = 'Colombo'): string
{
    return DB::table('iomdms.zones')->insertGetId(['zone_name' => $name, 'delivery_day' => 1], 'zone_id');
}

function zoneAssignmentBody(User $supervisor, string $from = '2026-12-19', ?string $to = '2026-12-31'): array
{
    return ['supervisor_id' => $supervisor->getKey(), 'effective_from' => $from, 'effective_to' => $to, 'confirmed' => true];
}

function zoneVersion(string $zone): string
{
    return DB::scalar('SELECT xmin::text FROM iomdms.zones WHERE zone_id = ?', [$zone]);
}

function managerAssignment(string $zone): object
{
    return DB::table('iomdms.supervisor_zone_assignments')->selectRaw('*, xmin::text as version')->where('zone_id', $zone)->firstOrFail();
}

test('zone creation succeeds independently of Supervisor assignment and offers assignment afterward', function () {
    $this->supervisor->forceFill(['profile_pic' => null])->save();
    $this->post(route('manager.zones.store'), ['zone_name' => '  Colombo   West  ', 'delivery_day' => 2])->assertRedirect(route('manager.zones.index'))->assertSessionHasNoErrors();
    $zone = DB::table('iomdms.zones')->sole();
    expect(Str::isUuid($zone->zone_id))->toBeTrue()->and($zone->zone_name)->toBe('Colombo West')->and((int) $zone->delivery_day)->toBe(2);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 0);
    $this->get(route('manager.zones.index'))->assertInertia(fn (Assert $p) => $p->component('manager/zones')->where('createdZone.zone_id', $zone->zone_id)->has('supervisors', 0)->where('days.1', 'Monday')->where('days.7', 'Sunday'));
    $this->assertDatabaseHas('iomdms.audit_logs', ['actor_user_id' => $this->manager->getKey(), 'entity_id' => $zone->zone_id, 'action' => 'zone.created']);
});

test('zone validation rejects invalid names, duplicates and delivery days', function (array $data, string $field) {
    managerZone('Colombo West');
    $this->postJson(route('manager.zones.store'), array_replace(['zone_name' => 'Gampaha', 'delivery_day' => 1], $data))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('iomdms.zones', 1);
})->with([
    [['zone_name' => ''], 'zone_name'], [['zone_name' => str_repeat('a', 161)], 'zone_name'], [['zone_name' => ' COLOMBO   west '], 'zone_name'],
    [['delivery_day' => 0], 'delivery_day'], [['delivery_day' => 8], 'delivery_day'], [['delivery_day' => 1.5], 'delivery_day'], [['delivery_day' => 'Monday'], 'delivery_day'],
    [['manager_id' => 'injected'], 'manager_id'],
]);

test('zone edits use optimistic versions and preserve route relationships', function () {
    $zone = managerZone();
    $version = zoneVersion($zone);
    $this->put(route('manager.zones.update', $zone), ['zone_name' => 'Colombo North', 'delivery_day' => 3, 'expected_version' => $version])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.zones', ['zone_id' => $zone, 'zone_name' => 'Colombo North', 'delivery_day' => 3]);
    $this->putJson(route('manager.zones.update', $zone), ['zone_name' => 'Stale name', 'delivery_day' => 4, 'expected_version' => $version])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
    $route = DB::table('iomdms.routes')->insertGetId(['route_name' => 'Workshop route', 'zone_id' => $zone, 'status' => 'approved'], 'route_id');
    $this->put(route('manager.zones.update', $zone), ['zone_name' => 'Colombo District', 'delivery_day' => 3, 'expected_version' => zoneVersion($zone)])->assertSessionHasNoErrors();
    $this->putJson(route('manager.zones.update', $zone), ['zone_name' => 'Colombo District', 'delivery_day' => 4, 'expected_version' => zoneVersion($zone)])->assertUnprocessable()->assertJsonValidationErrors('delivery_day');
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $route, 'zone_id' => $zone]);
    $this->deleteJson(route('manager.zones.show', $zone))->assertStatus(405);
});

test('Stock relationships also protect the established delivery day', function () {
    $worker = completedStaffTestUser('outside_worker');
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $worker->getKey())->value('zone_id');
    DB::table('iomdms.stocks')->insert(['outside_worker_id' => $worker->getKey(), 'week_start_date' => '2026-12-21', 'planned_quantity' => 1, 'status' => 'planned']);
    $this->putJson(route('manager.zones.update', $zone), ['zone_name' => 'Worker zone', 'delivery_day' => 7, 'expected_version' => zoneVersion($zone)])->assertUnprocessable()->assertJsonValidationErrors('delivery_day');
    $this->assertDatabaseCount('iomdms.stocks', 1);
});

function lifecycleChange(object $assignment, array $extra = []): array
{
    return ['expected_version' => $assignment->version, 'confirmed' => true, ...$extra];
}

test('ordinary assignments start today with mandatory inclusive end dates and session ownership', function () {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertSessionHasNoErrors();
    $a = managerAssignment($zone);
    expect($a->effective_from)->toBe('2026-12-19')->and($a->effective_to)->toBe('2026-12-31')->and($a->status)->toBe('active')->and($a->manager_id)->toBe($this->manager->getKey())->and(Str::isUuid($a->assignment_id))->toBeTrue()->and($a->assigned_at)->not->toBeNull();
    $this->get(route('manager.zones.index'))->assertInertia(fn (Assert $p) => $p->where('zones.data.0.current_assignment.effective_from', '2026-12-19')->where('zones.data.0.current_assignment.effective_to', '2026-12-31')->where('zones.data.0.current_assignment.can_renew', false));
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.manager_name', $this->manager->name);
});

test('assignment validation rejects forged, missing and non-current inputs', function (array $changes, string $field) {
    $zone = managerZone();
    $this->postJson(route('manager.zones.assign', $zone), array_replace(zoneAssignmentBody($this->supervisor), $changes))->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 0);
})->with([
    [['effective_from' => '2026-12-18'], 'effective_from'], [['effective_from' => '2026-12-20'], 'effective_from'],
    [['effective_from' => null], 'effective_from'], [['effective_to' => null], 'effective_to'], [['effective_to' => '2026-12-18'], 'effective_to'],
    [['manager_id' => 'forged'], 'manager_id'], [['status' => 'scheduled'], 'status'], [['cancelled_at' => '2026-12-19'], 'cancelled_at'],
    [['renewed_from_assignment_id' => (string) Str::uuid()], 'renewed_from_assignment_id'], [['description' => 'forged'], 'description'], [['confirmed' => false], 'confirmed'], [['supervisor_id' => 'invalid'], 'supervisor_id'],
]);

test('only active fully verified Supervisors are selectable and assignable', function (string $fault) {
    $zone = managerZone();
    match ($fault) {
        'email' => $this->supervisor->forceFill(['email_verified_at' => null])->save(),
        'password' => $this->supervisor->forceFill(['password_set_at' => null])->save(),
        'photo' => Storage::disk('local')->delete($this->supervisor->profile_pic),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $this->supervisor->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'deactivated' => $this->supervisor->forceFill(['account_status' => 'deactivated'])->save(),
        'role' => $this->supervisor->forceFill(['role' => 'manager'])->save(),
    };
    $this->get(route('manager.zones.index'))->assertInertia(fn (Assert $p) => $p->has('supervisors', 0));
    $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
})->with(['email', 'password', 'photo', 'onboarding', 'deactivated', 'role']);

test('overlap checks protect both zone and Supervisor and reject duplicate submissions', function () {
    $zone = managerZone();
    $other = managerZone('Gampaha');
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertSessionHasNoErrors();
    $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody(completedStaffTestUser('supervisor')))->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    $this->postJson(route('manager.zones.assign', $other), zoneAssignmentBody($this->supervisor))->assertUnprocessable();
    $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 1);
});

test('assignment picker excludes occupied Supervisors but releases expired and cancelled assignments', function (string $state, bool $available) {
    $zone = managerZone();
    $freeSupervisor = completedStaffTestUser('supervisor');
    if ($state === 'renewal') {
        $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-19', '2026-12-19'))->assertSessionHasNoErrors();
        $parent = managerAssignment($zone);
        $this->post(route('manager.zones.renew', [$zone, $parent->assignment_id]), lifecycleChange($parent, ['effective_to' => '2026-12-31']))->assertSessionHasNoErrors();
        $this->post(route('manager.zones.cancel', [$zone, $parent->assignment_id]), lifecycleChange($parent, ['reason' => 'Current assignment cancelled after review.']))->assertSessionHasNoErrors();
    } else {
        $values = ['manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $zone,
            'effective_from' => '2026-12-01', 'effective_to' => $state === 'expired' ? '2026-12-18' : ($state === 'final day' ? '2026-12-19' : '2026-12-31'), 'status' => 'active'];
        if ($state === 'cancelled') {
            $values = [...$values, ...assignmentTestCancellation($this->manager->getKey(), '2026-12-19')];
        }
        DB::table('iomdms.supervisor_zone_assignments')->insert($values);
    }
    $this->get(route('manager.zones.index'))->assertInertia(fn (Assert $page) => $page
        ->has('supervisors', $available ? 2 : 1)
        ->where('supervisors', fn ($rows): bool => collect($rows)->contains('user_id', $freeSupervisor->getKey()) && collect($rows)->contains('user_id', $this->supervisor->getKey()) === $available));
})->with([['current', false], ['final day', false], ['renewal', false], ['expired', true], ['cancelled', true]]);

test('removed review filter cannot be submitted as an assignment filter', function () {
    $this->getJson(route('manager.zones.index', ['assignment' => 'conflict']))->assertUnprocessable()->assertJsonValidationErrors('assignment');
});

test('renewal visibility and backend authority depend on the final business date', function (string $day, bool $canRenew, string $status) {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-19', '2026-12-21'))->assertSessionHasNoErrors();
    $a = managerAssignment($zone);
    CarbonImmutable::setTestNow(CarbonImmutable::parse($day.' 23:59:00', Stock::BUSINESS_TIMEZONE));
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.can_renew', $canRenew)->assertJsonPath('assignments.0.status', $status);
    $response = $this->postJson(route('manager.zones.renew', [$zone, $a->assignment_id]), lifecycleChange($a, ['effective_to' => '2026-12-31']));
    $canRenew ? $response->assertRedirect() : $response->assertUnprocessable()->assertJsonValidationErrors('assignment');
})->with([['2026-12-20', false, 'active'], ['2026-12-21', true, 'active'], ['2026-12-22', false, 'ended']]);

test('renewal creates contiguous linked history without rewriting its parent or granting early access', function () {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-19', '2026-12-19'))->assertSessionHasNoErrors();
    $a = managerAssignment($zone);
    $url = route('manager.zones.renew', [$zone, $a->assignment_id]);
    $this->postJson($url, lifecycleChange($a, ['effective_to' => '2026-12-19']))->assertUnprocessable()->assertJsonValidationErrors('effective_to');
    $this->postJson($url, lifecycleChange($a, ['effective_to' => null]))->assertUnprocessable();
    $renewer = completedStaffTestUser('manager');
    $this->actingAs($renewer)->post($url, lifecycleChange($a, ['effective_to' => '2026-12-31']))->assertSessionHasNoErrors();
    $child = DB::table('iomdms.supervisor_zone_assignments')->where('renewed_from_assignment_id', $a->assignment_id)->sole();
    expect($child->status)->toBe('scheduled');
    expect($child->effective_from)->toBe('2026-12-20')->and($child->effective_to)->toBe('2026-12-31')->and($child->supervisor_id)->toBe($a->supervisor_id)->and($child->zone_id)->toBe($zone)->and($child->manager_id)->toBe($renewer->getKey())->and($child->description)->toBe('Assignment extended from 19 December 2026 to 31 December 2026.');
    expect(DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $a->assignment_id)->first())->toEqual((object) array_diff_key((array) $a, ['version' => true]));
    $this->postJson($url, lifecycleChange($a, ['effective_to' => '2027-01-31']))->assertUnprocessable()->assertJsonValidationErrors('assignment');
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.effective', false);
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.status', 'scheduled')->assertJsonPath('assignments.1.status', 'active');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 00:00', Stock::BUSINESS_TIMEZONE));
    expect(app(WeeklyStockWorkforce::class)->currentZone($this->supervisor->getKey(), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'])->toBe($zone);
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.effective', true)->assertJsonPath('assignments.0.status', 'active')->assertJsonPath('assignments.1.status', 'ended');
    $this->assertDatabaseHas('iomdms.supervisor_zone_assignments', ['assignment_id' => $child->assignment_id, 'status' => 'scheduled']);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'zone.assignment_renewed', 'actor_user_id' => $renewer->getKey(), 'entity_id' => $child->assignment_id]);
});

test('renewal rechecks Supervisor eligibility and rejects forged fields and stale versions', function () {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-19', '2026-12-19'));
    $a = managerAssignment($zone);
    $url = route('manager.zones.renew', [$zone, $a->assignment_id]);
    $body = lifecycleChange($a, ['effective_to' => '2026-12-31']);
    $this->postJson($url, [...$body, 'supervisor_id' => (string) Str::uuid()])->assertUnprocessable();
    $this->postJson($url, [...$body, 'expected_version' => '0'])->assertUnprocessable();
    $this->supervisor->forceFill(['account_status' => 'deactivated'])->save();
    $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('supervisor_id');
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 1);
});

test('manufacturing full-week coverage accepts a contiguous linked renewal without granting it early', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 09:00', Stock::BUSINESS_TIMEZONE));
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-14', '2026-12-19'))->assertSessionHasNoErrors();
    $assignment = managerAssignment($zone);
    $week = CarbonImmutable::parse('2026-12-14', Stock::BUSINESS_TIMEZONE);
    $workforce = app(WeeklyStockWorkforce::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-19 09:00', Stock::BUSINESS_TIMEZONE));
    expect($workforce->coversWeek($this->supervisor->getKey(), $zone, $week->addDays(5), $week))->toBeFalse();
    $this->post(route('manager.zones.renew', [$zone, $assignment->assignment_id]), lifecycleChange($assignment, ['effective_to' => '2026-12-27']))->assertSessionHasNoErrors();
    expect($workforce->coversWeek($this->supervisor->getKey(), $zone, $week->addDays(5), $week))->toBeTrue();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 09:00', Stock::BUSINESS_TIMEZONE));
    expect($workforce->coversWeek($this->supervisor->getKey(), $zone, $week->addDays(6), $week))->toBeTrue();
});

test('cancellation preserves planned dates, records evidence and releases authority immediately', function () {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertSessionHasNoErrors();
    $a = managerAssignment($zone);
    $url = route('manager.zones.cancel', [$zone, $a->assignment_id]);
    $this->postJson($url, lifecycleChange($a, ['reason' => '  ']))->assertUnprocessable();
    $this->postJson($url, lifecycleChange($a, ['reason' => 'Approved responsibility transfer.', 'confirmed' => false]))->assertUnprocessable();
    $this->post($url, lifecycleChange($a, ['reason' => 'Approved responsibility transfer.']))->assertSessionHasNoErrors();
    $after = managerAssignment($zone);
    expect($after->effective_from)->toBe($a->effective_from)->and($after->effective_to)->toBe($a->effective_to)->and($after->assigned_at)->toBe($a->assigned_at)->and($after->status)->toBe('cancelled')->and($after->cancelled_by)->toBe($this->manager->getKey())->and($after->cancelled_at)->not->toBeNull()->and($after->cancellation_reason)->toBe('Approved responsibility transfer.');
    expect(app(WeeklyStockWorkforce::class)->currentZone($this->supervisor->getKey(), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'])->toBeNull();
    $this->postJson($url, lifecycleChange($after, ['reason' => 'Repeated cancellation attempt.']))->assertUnprocessable();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody(completedStaffTestUser('supervisor')))->assertSessionHasNoErrors();
    $this->post(route('manager.zones.assign', managerZone('Gampaha')), zoneAssignmentBody($this->supervisor))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 3);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'zone.assignment_cancelled', 'entity_id' => $a->assignment_id]);
    $history = $this->getJson(route('manager.zones.show', $zone))->assertOk()->json('assignments');
    expect(collect($history)->firstWhere('assignment_id', $a->assignment_id)['cancelled_by_name'])->toBe($this->manager->name);
});

test('automatic expiry removes authority and permits new assignment without rewriting history', function () {
    $zone = managerZone();
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-19', '2026-12-19'));
    $a = managerAssignment($zone);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 00:00', Stock::BUSINESS_TIMEZONE));
    $this->getJson(route('manager.zones.show', $zone))->assertJsonPath('assignments.0.status', 'ended')->assertJsonPath('assignments.0.effective', false)->assertJsonPath('assignments.0.can_renew', false);
    $this->get(route('manager.zones.index'))->assertInertia(fn (Assert $p) => $p->where('zones.data.0.current_assignment', null)->where('zones.data.0.assignment_state', 'ended'));
    $this->postJson(route('manager.zones.cancel', [$zone, $a->assignment_id]), lifecycleChange($a, ['reason' => 'Expired assignment cancellation.']))->assertUnprocessable();
    expect(app(AccountResponsibilities::class)->blockingWarnings($this->supervisor))->toBe([]);
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor, '2026-12-20', '2026-12-31'))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 2);
    $this->assertDatabaseHas('iomdms.supervisor_zone_assignments', ['assignment_id' => $a->assignment_id, 'status' => 'active', 'effective_to' => '2026-12-19']);
});

test('search and assignment filters combine with delivery day', function () {
    $zone = managerZone('Colombo');
    managerZone('Gampaha');
    $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor));
    $this->get(route('manager.zones.index', ['search' => 'col', 'delivery_day' => 1, 'assignment' => 'assigned']))->assertInertia(fn (Assert $p) => $p->where('zones.total', 1)->where('zones.data.0.current_supervisors.0', $this->supervisor->name));
    $this->get(route('manager.zones.index', ['assignment' => 'unassigned']))->assertInertia(fn (Assert $p) => $p->where('zones.total', 1)->where('zones.data.0.zone_name', 'Gampaha'));
});

test('other roles cannot directly read or mutate Manager zones', function (string $role) {
    $zone = managerZone();
    $id = (string) Str::uuid();
    $this->actingAs(completedStaffTestUser($role));
    $this->getJson(route('manager.zones.index'))->assertForbidden();
    $this->getJson(route('manager.zones.show', $zone))->assertForbidden();
    $this->postJson(route('manager.zones.store'), [])->assertForbidden();
    $this->putJson(route('manager.zones.update', $zone), [])->assertForbidden();
    $this->postJson(route('manager.zones.assign', $zone), [])->assertForbidden();
    $this->postJson(route('manager.zones.renew', [$zone, $id]), [])->assertForbidden();
    $this->postJson(route('manager.zones.cancel', [$zone, $id]), [])->assertForbidden();
})->with(['admin', 'supervisor', 'outside_worker', 'delivery_staff']);

test('guests and incomplete Managers cannot use Zone Management', function (string $fault, int $status) {
    match ($fault) {
        'guest' => auth()->logout(),
        'email' => $this->manager->forceFill(['email_verified_at' => null])->save(),
        'password' => $this->manager->forceFill(['password_set_at' => null])->save(),
        'photo' => Storage::disk('local')->delete($this->manager->profile_pic),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $this->manager->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'deactivated' => $this->manager->forceFill(['account_status' => 'deactivated'])->save(),
    };
    $this->getJson(route('manager.zones.index'))->assertStatus($status);
    $this->postJson(route('manager.zones.store'), [])->assertStatus($status);
})->with([['guest', 401], ['email', 403], ['password', 403], ['photo', 403], ['onboarding', 403], ['deactivated', 401]]);

test('nonexistent identifiers fail safely and audit failure rolls back assignment writes', function () {
    $this->getJson(route('manager.zones.show', (string) Str::uuid()))->assertNotFound();
    $zone = managerZone();
    $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody(User::factory()->create(['role' => 'supervisor'])))->assertUnprocessable();
    DB::listen(static function ($query): void {
        if (str_starts_with($query->sql, 'insert into "iomdms"."audit_logs"')) {
            throw new RuntimeException('Audit unavailable.');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->post(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor)))->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 0);
});

test('a database exclusion violation after the application check becomes a validation error', function () {
    $zone = managerZone();
    $injected = false;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$injected): void {
        if (! $injected && str_starts_with($sql, 'INSERT INTO iomdms.supervisor_zone_assignments')) {
            $injected = true;
            DB::statement($sql, $bindings);
        }
    });
    $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor))->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    expect($injected)->toBeTrue();
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 0);
});

test('unrelated database exceptions are not suppressed by assignment error handling', function () {
    $zone = managerZone();
    DB::statement('ALTER TABLE iomdms.supervisor_zone_assignments ADD CONSTRAINT ck_unrelated_assignment_check CHECK (false) NOT VALID');
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson(route('manager.zones.assign', $zone), zoneAssignmentBody($this->supervisor)))->toThrow(QueryException::class, 'ck_unrelated_assignment_check');
});
