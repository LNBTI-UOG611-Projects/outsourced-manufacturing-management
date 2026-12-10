<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function registryDriver(string $staffStatus = 'active', array $attributes = []): User
{
    $driver = User::factory()->create(['role' => 'delivery_staff', ...$attributes]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $driver->getKey(), 'employee_code' => (string) Str::uuid(), 'status' => $staffStatus]);
    DB::table('iomdms.delivery_staff')->insert(['user_id' => $driver->getKey()]);

    return $driver;
}

function registryVehicle(User $driver, string $number, string $status = 'available'): string
{
    return DB::table('iomdms.vehicles')->insertGetId([
        'number' => $number, 'status' => $status, 'owner_delivery_staff_id' => $driver->getKey(),
    ], 'vehicle_id');
}

function registryVersion(string $id): string
{
    return DB::table('iomdms.vehicles')->where('vehicle_id', $id)->selectRaw('xmin::text as version')->first()->version;
}

test('verified Admin registers a normalized vehicle with an atomic audit', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $driver = registryDriver();
    $this->actingAs($admin)->post(route('admin.vehicles.store'), [
        'number' => '  cab 1234  ', 'driver' => $driver->getKey(),
    ])->assertSessionHasNoErrors();
    $vehicle = DB::table('iomdms.vehicles')->sole();
    expect($vehicle->number)->toBe('CAB 1234')->and($vehicle->status)->toBe('available');
    $audit = DB::table('iomdms.audit_logs')->where('entity_id', $vehicle->vehicle_id)->sole();
    expect($audit->actor_user_id)->toBe($admin->getKey())
        ->and($audit->action)->toBe('vehicle.registered')
        ->and($audit->old_values)->toBeNull()
        ->and(json_decode($audit->new_values, true)['owner_delivery_staff_id'])->toBe($driver->getKey());
});

test('registry filters and paginates with Supervisor props', function () {
    for ($i = 0; $i < 16; $i++) {
        registryVehicle(registryDriver('active', ['name' => $i === 0 ? 'Find me' : 'Another Driver']), sprintf('VEH-%02d', $i), $i === 0 ? 'unavailable' : 'available');
    }
    $this->actingAs(User::factory()->create(['role' => 'supervisor']))
        ->get(route('supervisor.vehicles.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/vehicles')->where('vehicles.total', 16)->has('vehicles.data', 1)->has('drivers', 0));
    foreach (['find ME', 'veh-00'] as $search) {
        $this->get(route('supervisor.vehicles.index', ['search' => $search, 'status' => 'unavailable']))
            ->assertInertia(fn (Assert $page) => $page->where('vehicles.total', 1)->where('vehicles.data.0.number', 'VEH-00'));
    }
    $this->get(route('supervisor.vehicles.index', ['search' => '%']))
        ->assertInertia(fn (Assert $page) => $page->where('vehicles.total', 0));
});

test('registry roles are enforced at every endpoint', function () {
    $vehicle = registryVehicle(registryDriver(), 'AUTH-1');
    $readRoles = ['admin', 'manager', 'supervisor'];
    foreach ($readRoles as $role) {
        $this->getJson(route("$role.vehicles.index"))->assertUnauthorized();
    }
    $store = route('admin.vehicles.store');
    $number = route('admin.vehicles.update', $vehicle);
    $availability = route('supervisor.vehicles.availability.update', $vehicle);
    $this->postJson($store)->assertUnauthorized();
    $this->patchJson($number)->assertUnauthorized();
    $this->patchJson($availability)->assertUnauthorized();

    foreach ([...$readRoles, 'delivery_staff', 'outside_worker'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]));
        foreach ($readRoles as $workspace) {
            $this->getJson(route("$workspace.vehicles.index"))->assertStatus($workspace === $role ? 200 : 403);
        }
        $this->postJson($store)->assertStatus($role === 'admin' ? 422 : 403);
        $this->patchJson($number)->assertStatus($role === 'admin' ? 422 : 403);
        $this->patchJson($availability)->assertStatus($role === 'supervisor' ? 422 : 403);
    }
    $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']))->postJson($store)->assertForbidden();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('ineligible Drivers, duplicate numbers or owners and invalid values cannot register', function () {
    $owner = registryDriver();
    registryVehicle($owner, 'Legacy-mix');
    $eligible = registryDriver();
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $url = route('admin.vehicles.store');
    $valid = ['number' => 'NEW-1', 'driver' => $eligible->getKey()];
    foreach ([
        User::factory()->create(['role' => 'delivery_staff']),
        registryDriver('inactive'),
        registryDriver('active', ['account_status' => 'deactivated']),
        registryDriver('active', ['email_verified_at' => null]),
        registryDriver('active', ['role' => 'supervisor']),
        $owner,
    ] as $driver) {
        $this->postJson($url, [...$valid, 'driver' => $driver->getKey()])->assertUnprocessable()->assertJsonValidationErrors('driver');
    }
    $this->postJson($url, [...$valid, 'number' => ' legacy-MIX '])->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->postJson($url, [...$valid, 'number' => str_repeat('X', 41), 'status' => 'broken'])->assertUnprocessable()->assertJsonValidationErrors(['number', 'status']);
    $this->assertDatabaseCount('iomdms.vehicles', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('updates preserve ownership, audit old and new values and reject stale writes', function () {
    $owner = registryDriver();
    $id = registryVehicle($owner, 'BEFORE');
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $url = route('admin.vehicles.update', $id);
    $payload = ['number' => ' after ', 'version' => registryVersion($id)];
    $this->patchJson($url, [...$payload, 'owner_delivery_staff_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('owner_delivery_staff_id');
    $this->patchJson($url, [...$payload, 'status' => 'unavailable'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->patch($url, $payload)->assertSessionHasNoErrors();
    $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->assertDatabaseHas('iomdms.vehicles', ['vehicle_id' => $id, 'number' => 'AFTER', 'status' => 'available', 'owner_delivery_staff_id' => $owner->getKey()]);
    $audit = DB::table('iomdms.audit_logs')->where('entity_id', $id)->sole();
    expect(json_decode($audit->old_values, true)['number'])->toBe('BEFORE')
        ->and(json_decode($audit->new_values, true)['number'])->toBe('AFTER')
        ->and(json_decode($audit->new_values, true)['status'])->toBe('available');
});

test('Supervisor reviews current assignment impact and preserves journeys when changing availability', function (string $status) {
    $driver = registryDriver();
    $id = registryVehicle($driver, 'JOURNEY-1');
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Fixture zone', 'delivery_day' => 1], 'zone_id');
    $route = DB::table('iomdms.routes')->insertGetId(['zone_id' => $zone, 'route_name' => 'Fixture route', 'status' => 'approved'], 'route_id');
    $assignment = DB::table('iomdms.route_assignments')->insertGetId([
        'route_id' => $route, 'vehicle_id' => $id, 'delivery_staff_id' => $driver->getKey(),
        'schedule_date' => now()->toDateString(), 'status' => $status, 'started_at' => $status === 'in_progress' ? now() : null,
    ], 'assign_id');
    $before = DB::table('iomdms.route_assignments')->where('assign_id', $assignment)->first();
    $supervisor = User::factory()->create(['role' => 'supervisor']);
    $token = hash('sha256', "$status:$assignment");
    $this->actingAs($supervisor)->get(route('supervisor.vehicles.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where("vehicles.data.0.assignment_impact.$status", 1)
            ->where('vehicles.data.0.assignment_impact.token', $token));
    $url = route('supervisor.vehicles.availability.update', $id);
    $payload = ['status' => 'unavailable', 'version' => registryVersion($id), 'assignment_token' => $token];
    $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $confirmed = [...$payload, 'confirmed' => true];
    $this->patchJson($url, [...$confirmed, 'number' => 'OTHER', 'driver' => $driver->getKey()])
        ->assertUnprocessable()->assertJsonValidationErrors(['number', 'driver']);
    $this->patchJson($url, [...$confirmed, 'assignment_token' => hash('sha256', '')])
        ->assertUnprocessable()->assertJsonValidationErrors('assignment_token');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $this->patch($url, $confirmed)->assertSessionHasNoErrors();
    $this->patchJson($url, $confirmed)->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->assertDatabaseHas('iomdms.vehicles', ['vehicle_id' => $id, 'number' => 'JOURNEY-1', 'status' => 'unavailable']);
    expect(DB::table('iomdms.route_assignments')->where('assign_id', $assignment)->first())->toEqual($before);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $id, 'actor_user_id' => $supervisor->getKey(), 'action' => 'vehicle.updated']);
})->with(['scheduled', 'in_progress']);

test('audit failure rolls back registration and revoked sessions cannot write', function () {
    $driver = registryDriver();
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $url = route('admin.vehicles.store');
    $payload = ['number' => 'ROLLBACK', 'driver' => $driver->getKey()];
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'vehicle.registered') NOT VALID");
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson($url, $payload))->toThrow(QueryException::class);
    $this->withExceptionHandling()->withoutMiddleware(EnforceActiveAccountSession::class)
        ->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'stale'])
        ->postJson($url, $payload)->assertForbidden();
    $this->assertDatabaseCount('iomdms.vehicles', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});
