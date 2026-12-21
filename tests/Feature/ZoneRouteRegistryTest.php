<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function routeRegistryStaff(string $role, ?string $zone = null): User
{
    $user = User::factory()->create(['role' => $role]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $user->getKey(), 'employee_code' => (string) Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    giveStaffTestPhoto($user);
    $table = match ($role) {
        'supervisor' => 'supervisors',
        'manager' => 'managers',
        'delivery_staff' => 'delivery_staff',
        'outside_worker' => 'outside_workers',
    };
    $extra = $role === 'outside_worker' ? ['zone_id' => $zone, 'address' => 'Synthetic'] : ($role === 'delivery_staff' ? ['zone_id' => $zone ?? routeRegistryZone()] : []);
    DB::table("iomdms.$table")->insert(['user_id' => $user->getKey(), ...$extra]);

    return $user;
}

function routeRegistryZone(string $name = 'Zone A'): string
{
    return DB::table('iomdms.zones')->insertGetId(['zone_name' => $name, 'delivery_day' => 1], 'zone_id');
}

function routeRegistryAssignment(User $supervisor, string $zone, array $overrides = []): string
{
    return DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'supervisor_id' => $supervisor->getKey(), 'zone_id' => $zone,
        'manager_id' => routeRegistryStaff('manager')->getKey(),
        'status' => 'active', 'effective_from' => now()->toDateString(), 'effective_to' => '2099-12-31', ...$overrides, ...(($overrides['status'] ?? '') === 'cancelled' ? assignmentTestCancellation(routeRegistryStaff('manager')->getKey(), $overrides['effective_from'] ?? now()->toDateString()) : []),
    ], 'assignment_id');
}

function routeRegistryRow(string $zone, string $name = 'Existing route', string $status = 'proposed'): string
{
    return DB::table('iomdms.routes')->insertGetId(['zone_id' => $zone, 'route_name' => $name, 'status' => $status], 'route_id');
}

function routeRegistryVersion(string $id): string
{
    return DB::table('iomdms.routes')->where('route_id', $id)->selectRaw('xmin::text as version')->first()->version;
}

test('route workspace and mutation permissions are enforced for every role', function () {
    $id = routeRegistryRow(routeRegistryZone());
    $manager = route('manager.routes.index');
    $supervisor = route('supervisor.routes.index');
    $store = route('supervisor.routes.store');
    $update = route('supervisor.routes.update', $id);
    $this->getJson($manager)->assertUnauthorized();
    $this->getJson($supervisor)->assertUnauthorized();
    $this->postJson($store)->assertUnauthorized();
    $this->patchJson($update)->assertUnauthorized();
    foreach (['admin', 'delivery_staff', 'outside_worker', 'manager', 'supervisor'] as $role) {
        $this->actingAs(completedStaffTestUser($role));
        $this->getJson($manager)->assertStatus($role === 'manager' ? 200 : 403);
        $this->getJson($supervisor)->assertStatus($role === 'supervisor' ? 200 : 403);
        $this->postJson($store)->assertStatus($role === 'supervisor' ? 422 : 403);
        $this->patchJson($update)->assertStatus($role === 'supervisor' ? 422 : 403);
    }
    $this->deleteJson($update)->assertMethodNotAllowed();
    $this->postJson("$update/approve")->assertNotFound();
    $this->actingAs(User::factory()->unverified()->create(['role' => 'supervisor']))->postJson($store)->assertForbidden();
});

test('supervisor scope survives pagination and search and manager sees all zones', function () {
    legacyAssignmentConflicts();
    $supervisor = routeRegistryStaff('supervisor');
    $zone = routeRegistryZone('North');
    $other = routeRegistryZone('South');
    routeRegistryAssignment($supervisor, $zone, ['effective_to' => now()->toDateString()]);
    routeRegistryAssignment($supervisor, $zone);
    for ($i = 0; $i < 17; $i++) {
        routeRegistryRow($zone, sprintf('Shared %02d', $i), $i === 0 ? 'approved' : 'proposed');
    }
    routeRegistryRow($other, 'Shared secret', 'cancelled');
    $url = route('supervisor.routes.index');
    $this->actingAs($supervisor)->get($url.'?search=shared&page=2')
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/routes')->has('zones', 1)
            ->where('routes.total', 17)->has('routes.data', 2)->where('routes.data.0.zone_id', $zone));
    $this->get($url.'?zone_id='.$other)->assertInertia(fn (Assert $page) => $page->where('routes.total', 0)->where('filters.zone_id', ''));
    $this->get($url.'?search=NorTH&status=approved')->assertInertia(fn (Assert $page) => $page->where('routes.total', 1));
    $this->get($url.'?search=%25')->assertInertia(fn (Assert $page) => $page->where('routes.total', 0));
    $this->actingAs(completedStaffTestUser('manager'))->get(route('manager.routes.index'))
        ->assertInertia(fn (Assert $page) => $page->component('manager/routes')->has('zones', 2)->where('routes.total', 18)->missing('routes.data.0.version'));
});

test('terminal and non-effective assignments do not grant access', function () {
    legacyAssignmentConflicts();
    $supervisor = routeRegistryStaff('supervisor');
    $this->actingAs($supervisor);
    foreach ([
        ['effective_from' => now()->addDay()->toDateString()],
        ['effective_from' => now()->subDays(2)->toDateString(), 'effective_to' => now()->subDay()->toDateString()],
        ['status' => 'cancelled'],
        ['status' => 'active', 'effective_from' => now()->addDay()->toDateString()],
        ['status' => 'ended'],
    ] as $index => $overrides) {
        $zone = routeRegistryZone("Restricted $index");
        routeRegistryAssignment($supervisor, $zone, $overrides);
        $id = routeRegistryRow($zone);
        $this->postJson(route('supervisor.routes.store'), ['zone_id' => $zone, 'route_name' => 'Denied'])
            ->assertUnprocessable()->assertJsonValidationErrors('zone_id');
        $this->patchJson(route('supervisor.routes.update', $id), ['route_name' => 'Denied', 'version' => routeRegistryVersion($id)])->assertNotFound();
    }
    $this->get(route('supervisor.routes.index'))->assertInertia(fn (Assert $page) => $page->where('routes.total', 0)->has('zones', 0));
});

test('creation permits repeated trimmed names and rejects invalid or crafted payloads', function () {
    $supervisor = routeRegistryStaff('supervisor');
    $zone = routeRegistryZone();
    routeRegistryAssignment($supervisor, $zone);
    $url = route('supervisor.routes.store');
    $this->actingAs($supervisor);
    $payload = ['zone_id' => $zone, 'route_name' => '  Proposed name  '];
    foreach (['', '   ', str_repeat('a', 181)] as $name) {
        $this->postJson($url, [...$payload, 'route_name' => $name])->assertUnprocessable()->assertJsonValidationErrors('route_name');
    }
    foreach (['broken-uuid', (string) Str::uuid(), routeRegistryZone('Other zone')] as $id) {
        $this->postJson($url, [...$payload, 'zone_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('zone_id');
    }
    foreach (['status', 'optimization_status', 'estimated_duration_min', 'generated_at'] as $field) {
        $this->postJson($url, [...$payload, $field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $this->patchJson(route('supervisor.routes.update', 'bad-uuid'), [])->assertNotFound();
    foreach (range(1, 2) as $attempt) {
        $this->post($url, $payload)->assertSessionHasNoErrors();
    }
    $this->assertDatabaseCount('iomdms.routes', 2);
    foreach (DB::table('iomdms.routes')->get() as $row) {
        expect($row->route_name)->toBe('Proposed name')->and($row->status)->toBe('proposed')
            ->and($row->generated_at)->toBeNull()->and($row->optimization_status)->toBe('not_optimized')->and($row->estimated_duration_min)->toBeNull();
        $audit = DB::table('iomdms.audit_logs')->where('entity_id', $row->route_id)->sole();
        expect($audit->actor_user_id)->toBe($supervisor->getKey())->and($audit->action)->toBe('route.created')->and($audit->old_values)->toBeNull();
    }
});

test('rename preserves route details, stops and assignments and rejects stale or immutable changes', function () {
    $supervisor = routeRegistryStaff('supervisor');
    $zone = routeRegistryZone();
    routeRegistryAssignment($supervisor, $zone);
    $id = routeRegistryRow($zone);
    $worker = routeRegistryStaff('outside_worker', $zone);
    $driver = routeRegistryStaff('delivery_staff');
    $vehicle = DB::table('iomdms.vehicles')->insertGetId(['owner_delivery_staff_id' => $driver->getKey(), 'number' => 'ROUTE-TEST', 'status' => 'available'], 'vehicle_id');
    DB::table('iomdms.route_stops')->insert(['route_id' => $id, 'outside_worker_id' => $worker->getKey(), 'stop_sequence' => 1]);
    DB::table('iomdms.route_assignments')->insert(['route_id' => $id, 'vehicle_id' => $vehicle, 'delivery_staff_id' => $driver->getKey(), 'schedule_date' => now()->toDateString()]);
    $metadata = ['optimization_status' => 'optimized', 'estimated_duration_min' => 21, 'generated_at' => '2026-12-10 08:00:00+00'];
    DB::table('iomdms.routes')->where('route_id', $id)->update($metadata);
    $beforeStop = DB::table('iomdms.route_stops')->sole();
    $beforeAssignment = DB::table('iomdms.route_assignments')->sole();
    $this->actingAs($supervisor);
    $url = route('supervisor.routes.update', $id);
    $data = ['route_name' => 'Renamed', 'version' => routeRegistryVersion($id)];
    foreach (['zone_id', 'status', ...array_keys($metadata)] as $field) {
        $this->patchJson($url, [...$data, $field => 'forbidden'])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    foreach (['approved', 'rejected'] as $status) {
        $locked = routeRegistryRow($zone, $status, $status);
        $this->patchJson(route('supervisor.routes.update', $locked), [...$data, 'version' => routeRegistryVersion($locked)])
            ->assertUnprocessable()->assertJsonValidationErrors('route_name');
    }
    $this->patch($url, $data)->assertSessionHasNoErrors();
    $this->patchJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->patch($url, [...$data, 'version' => routeRegistryVersion($id)])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $id, 'zone_id' => $zone, 'status' => 'proposed', 'route_name' => 'Renamed', ...$metadata]);
    expect(DB::table('iomdms.route_stops')->sole())->toEqual($beforeStop)
        ->and(DB::table('iomdms.route_assignments')->sole())->toEqual($beforeAssignment);
    $audit = DB::table('iomdms.audit_logs')->sole();
    expect($audit->action)->toBe('route.renamed')->and($audit->actor_user_id)->toBe($supervisor->getKey())
        ->and(json_decode($audit->old_values, true)['route_name'])->toBe('Existing route')
        ->and(json_decode($audit->new_values, true)['route_name'])->toBe('Renamed');
});

test('assignment loss and a revoked or inactive actor prevent registry writes', function () {
    $supervisor = routeRegistryStaff('supervisor');
    $zone = routeRegistryZone();
    $assignment = routeRegistryAssignment($supervisor, $zone);
    $id = routeRegistryRow($zone);
    $data = ['route_name' => 'Denied', 'version' => routeRegistryVersion($id)];
    $url = route('supervisor.routes.update', $id);
    $this->actingAs($supervisor)->get(route('supervisor.routes.index'))->assertOk();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $assignment)->update(assignmentTestCancellation());
    $this->patchJson($url, $data)->assertNotFound();
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $assignment)->update(assignmentTestReactivation());
    $this->withoutMiddleware(EnforceActiveAccountSession::class)
        ->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'revoked'])
        ->patchJson($url, $data)->assertForbidden();
    $supervisor->forceFill(['account_status' => 'deactivated'])->save();
    $this->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => $supervisor->sessionFingerprint()])
        ->patchJson($url, $data)->assertForbidden();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $id, 'route_name' => 'Existing route']);
});

test('an audit insertion failure rolls back route creation', function () {
    $supervisor = routeRegistryStaff('supervisor');
    $zone = routeRegistryZone();
    routeRegistryAssignment($supervisor, $zone);
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'route.created') NOT VALID");
    $this->actingAs($supervisor)->withoutExceptionHandling();
    expect(fn () => $this->postJson(route('supervisor.routes.store'), ['zone_id' => $zone, 'route_name' => 'Rollback']))->toThrow(QueryException::class);
    $this->assertDatabaseCount('iomdms.routes', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});
