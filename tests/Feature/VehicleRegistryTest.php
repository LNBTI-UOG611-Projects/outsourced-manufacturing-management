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
    DB::table('iomdms.company_staff')->insert(['user_id' => $driver->getKey(), 'employee_code' => (string) Str::uuid(), 'onboarding_status' => $staffStatus === 'active' ? 'completed' : 'pending', 'onboarding_completed_at' => $staffStatus === 'active' ? now() : null]);
    DB::table('iomdms.delivery_staff')->insert(['user_id' => $driver->getKey(), 'zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => (string) Str::uuid(), 'delivery_day' => 1], 'zone_id')]);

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

test('the separate Admin vehicle registration and editing endpoints are removed', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->get('/admin/vehicles')->assertNotFound();
    $this->postJson('/admin/vehicles', ['number' => 'REMOVED'])->assertNotFound();
    $this->patchJson('/admin/vehicles/'.Str::uuid(), ['number' => 'REMOVED'])->assertNotFound();
    $this->assertDatabaseCount('iomdms.vehicles', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('registry filters and paginates with Supervisor props', function () {
    for ($i = 0; $i < 16; $i++) {
        registryVehicle(registryDriver('active', ['name' => $i === 0 ? 'Find me' : 'Another Driver']), sprintf('VEH-%02d', $i), $i === 0 ? 'unavailable' : 'available');
    }
    $this->actingAs(completedStaffTestUser('supervisor'))
        ->get(route('supervisor.vehicles.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/vehicles')->where('vehicles.total', 16)->has('vehicles.data', 1));
    foreach (['find ME', 'veh-00'] as $search) {
        $this->get(route('supervisor.vehicles.index', ['search' => $search, 'status' => 'unavailable']))
            ->assertInertia(fn (Assert $page) => $page->where('vehicles.total', 1)->where('vehicles.data.0.number', 'VEH-00'));
    }
    $this->get(route('supervisor.vehicles.index', ['search' => '%']))
        ->assertInertia(fn (Assert $page) => $page->where('vehicles.total', 0));
});

test('only Supervisors can write availability and Managers retain read only access', function () {
    $vehicle = registryVehicle(registryDriver(), 'AUTH-1');
    $url = route('supervisor.vehicles.availability.update', $vehicle);
    $this->patchJson($url)->assertUnauthorized();
    foreach (['admin', 'manager', 'supervisor', 'delivery_staff', 'outside_worker'] as $role) {
        $this->actingAs(completedStaffTestUser($role));
        $this->patchJson($url)->assertStatus($role === 'supervisor' ? 422 : 403);
        foreach (['manager', 'supervisor'] as $workspace) {
            $this->getJson(route("$workspace.vehicles.index"))->assertStatus($workspace === $role ? 200 : 403);
        }
    }
    $this->actingAs(User::factory()->unverified()->create(['role' => 'supervisor']))
        ->patchJson($url)->assertForbidden();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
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
    $supervisor = completedStaffTestUser('supervisor');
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

test('a vehicle can be marked available only after the Driver finishes onboarding', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $vehicle = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $driver->user_id);
    $vehicle->update(['status' => 'unavailable']);
    $id = $vehicle->value('vehicle_id');
    $staff = DB::table('iomdms.company_staff')->where('user_id', $driver->user_id);
    $staff->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
    $this->actingAs(completedStaffTestUser('supervisor'));
    $url = route('supervisor.vehicles.availability.update', $id);
    $payload = ['status' => 'available', 'version' => registryVersion($id), 'confirmed' => true];

    $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($vehicle->value('status'))->toBe('unavailable');
    $staff->update(['onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    $photo = $driver->profile_pic;
    $driver->forceFill(['profile_pic' => null])->saveOrFail();
    $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($vehicle->value('status'))->toBe('unavailable');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $driver->forceFill(['profile_pic' => $photo])->saveOrFail();
    $this->patch($url, $payload)->assertSessionHasNoErrors();
    expect($vehicle->value('status'))->toBe('available');
});

test('audit failure rolls back availability and revoked sessions cannot write', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $id = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $driver->getKey())->value('vehicle_id');
    $this->actingAs(completedStaffTestUser('supervisor'));
    $url = route('supervisor.vehicles.availability.update', $id);
    $payload = ['status' => 'unavailable', 'version' => registryVersion($id), 'assignment_token' => hash('sha256', ''), 'confirmed' => true];
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'vehicle.updated') NOT VALID");
    $this->withoutExceptionHandling();
    expect(fn () => $this->patchJson($url, $payload))->toThrow(QueryException::class);
    $this->assertDatabaseHas('iomdms.vehicles', ['vehicle_id' => $id, 'status' => 'available']);
    $this->withExceptionHandling()->withoutMiddleware(EnforceActiveAccountSession::class)
        ->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'stale'])
        ->patchJson($url, $payload)->assertForbidden();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});
