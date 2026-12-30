<?php

use App\Distribution\DriverAvailability;
use App\Distribution\DriverAvailabilityLookup;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function journeyStaff(string $role, string $table, array $profile = [], array $identity = [], string $staff = 'active'): User
{
    $user = User::factory()->create(['role' => $role, ...$identity]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $user->getKey(), 'employee_code' => (string) Str::uuid(), 'onboarding_status' => $staff === 'active' ? 'completed' : 'pending', 'onboarding_completed_at' => $staff === 'active' ? now() : null]);
    giveStaffTestPhoto($user);
    if ($table === 'delivery_staff') {
        $profile += ['zone_id' => DB::table('iomdms.zones')->where('zone_name', 'North')->value('zone_id')];
    }
    DB::table("iomdms.$table")->insert(['user_id' => $user->getKey(), ...$profile]);

    return $user;
}

function journeyVehicle(User $driver, string $status = 'available'): string
{
    return DB::table('iomdms.vehicles')->insertGetId(['number' => (string) Str::uuid(), 'owner_delivery_staff_id' => $driver->getKey(), 'status' => $status], 'vehicle_id');
}

function journeyReadyRoute(string $zone, User $worker, string $status = 'proposed', ?int $sequence = 1): string
{
    $route = DB::table('iomdms.routes')->insertGetId(['route_name' => 'Fixture route', 'zone_id' => $zone, 'status' => $status], 'route_id');
    DB::table('iomdms.route_stops')->insert(['route_id' => $route, 'outside_worker_id' => $worker->getKey(), 'stop_sequence' => $sequence]);

    return $route;
}

function journeyVersion(string $id): string
{
    return DB::table('iomdms.route_assignments')->where('assign_id', $id)->selectRaw('xmin::text as version')->first()->version;
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo'));
    $this->date = now()->toDateString();
    $this->later = now()->addWeek()->toDateString();
    $this->zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'North'], 'zone_id');
    $this->otherZone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'South'], 'zone_id');
    $this->actor = journeyStaff('supervisor', 'supervisors');
    $this->manager = journeyStaff('manager', 'managers');
    $this->assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'supervisor_id' => $this->actor->getKey(), 'manager_id' => $this->manager->getKey(), 'zone_id' => $this->zone, 'status' => 'active', 'effective_from' => $this->date, 'effective_to' => '2099-12-31',
    ], 'assignment_id');
    $this->worker = journeyStaff('outside_worker', 'outside_workers', ['zone_id' => $this->zone, 'address' => 'Synthetic address', 'latitude' => 0, 'longitude' => 0]);
    $this->driver = journeyStaff('delivery_staff', 'delivery_staff');
    $this->vehicle = journeyVehicle($this->driver);
    $this->route = journeyReadyRoute($this->zone, $this->worker);
    $this->url = route('supervisor.journeys.store');
    $this->payload = ['route_id' => $this->route, 'driver_id' => $this->driver->getKey(), 'schedule_date' => $this->date];
    $this->mock(DriverAvailabilityLookup::class)->shouldReceive('forDate')->andReturn(DriverAvailability::Available)->byDefault();
});

test('workspace, selection and mutations respect roles and zone assignments', function () {
    $southWorker = journeyStaff('outside_worker', 'outside_workers', ['zone_id' => $this->otherZone, 'address' => 'South', 'latitude' => 0, 'longitude' => 0]);
    $south = journeyReadyRoute($this->otherZone, $southWorker);
    $id = DB::table('iomdms.route_assignments')->insertGetId(['route_id' => $south, 'schedule_date' => $this->date, 'delivery_staff_id' => $this->driver->getKey(), 'vehicle_id' => $this->vehicle], 'assign_id');
    $manager = route('manager.journeys.index');
    $options = route('supervisor.journeys.options', ['route_id' => $south, 'date' => $this->date]);
    $edit = route('supervisor.journeys.update', $id);
    $cancel = route('supervisor.journeys.cancel', $id);
    $changes = ['driver_id' => $this->driver->getKey(), 'schedule_date' => $this->later, 'version' => journeyVersion($id)];
    $confirmation = ['confirmed' => true, 'version' => journeyVersion($id)];
    $this->getJson($this->url)->assertUnauthorized();
    $this->postJson($this->url, $this->payload)->assertUnauthorized();
    foreach (['admin', 'delivery_staff', 'outside_worker', 'manager'] as $role) {
        $this->actingAs(completedStaffTestUser($role));
        $this->getJson($this->url)->assertForbidden();
        $this->getJson($manager)->assertStatus($role === 'manager' ? 200 : 403);
        $this->postJson($this->url, $this->payload)->assertForbidden();
        $this->patchJson($edit, $changes)->assertForbidden();
        $this->postJson($cancel, $confirmation)->assertForbidden();
    }
    $this->actingAs($this->manager)->get($manager)
        ->assertInertia(fn (Assert $page) => $page->component('manager/journeys')->where('journeys.total', 1)->has('routes', 0));
    $this->actingAs($this->actor)->get($this->url)
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/journeys')->where('journeys.total', 0)->has('routes', 1));
    $this->getJson($options)->assertNotFound();
    $this->postJson($this->url, [...$this->payload, 'route_id' => $south])->assertNotFound();
    $this->patchJson($edit, $changes)->assertNotFound();
    $this->postJson($cancel, $confirmation)->assertNotFound();
    foreach ([
        ['effective_from' => now()->addDay()->toDateString()],
        ['effective_from' => now()->subDays(2)->toDateString(), 'effective_to' => now()->subDay()->toDateString()],
        ['status' => 'cancelled'],
    ] as $change) {
        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(($change['status'] ?? '') === 'cancelled' ? assignmentTestCancellation() : $change);
        $this->postJson($this->url, $this->payload)->assertNotFound();
    }
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('approved routes reject every Supervisor assignment mutation while preserving their assignment and audit', function () {
    $this->actingAs($this->actor)->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $row = DB::table('iomdms.route_assignments')->sole();
    DB::table('iomdms.routes')->where('route_id', $this->route)->update(['status' => 'approved']);
    $this->postJson($this->url, [...$this->payload, 'schedule_date' => $this->later])->assertUnprocessable()->assertJsonValidationErrors('route_id');
    $this->patchJson(route('supervisor.journeys.update', $row->assign_id), ['driver_id' => $this->driver->getKey(), 'schedule_date' => $this->later, 'version' => journeyVersion($row->assign_id)])
        ->assertUnprocessable()->assertJsonValidationErrors('route_id');
    $this->postJson(route('supervisor.journeys.cancel', $row->assign_id), ['confirmed' => true, 'version' => journeyVersion($row->assign_id)])
        ->assertUnprocessable()->assertJsonValidationErrors('route_id');
    expect(DB::table('iomdms.route_assignments')->sole())->toEqual($row);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
});

test('route readiness and dates are validated and new assignments leave protected fields null', function () {
    $this->actingAs($this->actor);
    foreach ([
        journeyReadyRoute($this->zone, $this->worker, 'approved'),
        journeyReadyRoute($this->zone, $this->worker, 'cancelled'),
        journeyReadyRoute($this->zone, $this->worker, sequence: null),
        journeyReadyRoute($this->zone, $this->worker, sequence: 2),
        DB::table('iomdms.routes')->insertGetId(['zone_id' => $this->zone, 'route_name' => 'Empty', 'status' => 'proposed'], 'route_id'),
        journeyReadyRoute($this->zone, journeyStaff('outside_worker', 'outside_workers', ['zone_id' => $this->zone, 'address' => 'Missing'])),
        journeyReadyRoute($this->zone, journeyStaff('outside_worker', 'outside_workers', ['zone_id' => $this->otherZone, 'address' => 'Wrong zone', 'latitude' => 0, 'longitude' => 0])),
        journeyReadyRoute($this->zone, journeyStaff('outside_worker', 'outside_workers', ['zone_id' => $this->zone, 'address' => 'Inactive', 'latitude' => 0, 'longitude' => 0], staff: 'inactive')),
    ] as $route) {
        $this->postJson($this->url, [...$this->payload, 'route_id' => $route])->assertUnprocessable()->assertJsonValidationErrors('route_id');
    }
    foreach ([now()->subWeek()->toDateString(), now()->addDay()->toDateString(), 'not-date'] as $date) {
        $this->postJson($this->url, [...$this->payload, 'schedule_date' => $date])->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    }
    $this->postJson($this->url, [...$this->payload, 'route_id' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('route_id');
    foreach (['vehicle_id', 'status', 'driver_agreement_id', 'planned_dist_km', 'started_at'] as $field) {
        $this->postJson($this->url, [...$this->payload, $field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $stop = DB::table('iomdms.route_stops')->where('route_id', $this->route)->sole();
    $this->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $row = DB::table('iomdms.route_assignments')->sole();
    expect($row->status)->toBe('scheduled')->and($row->vehicle_id)->toBe($this->vehicle);
    foreach (['driver_agreement_id', 'started_at', 'finished_at', 'planned_dist_km', 'actual_dist_km', 'payable_dist_km', 'dist_confirmed_at', 'dist_confirmed_by'] as $field) {
        expect($row->$field)->toBeNull();
    }
    expect(DB::table('iomdms.route_stops')->where('route_id', $this->route)->sole())->toEqual($stop);
    $audit = DB::table('iomdms.audit_logs')->sole();
    expect($audit->action)->toBe('journey.created')->and($audit->actor_user_id)->toBe($this->actor->getKey())
        ->and(json_decode($audit->new_values, true)['vehicle_id'])->toBe($this->vehicle);
});

test('date-specific availability is fail closed, and active identity and available owned vehicles are required', function () {
    $this->actingAs($this->actor);
    $lookup = app(DriverAvailabilityLookup::class);
    $lookup->shouldReceive('forDate')->with($this->driver->getKey(), $this->date)->andReturn(DriverAvailability::Unavailable);
    $lookup->shouldReceive('forDate')->with($this->driver->getKey(), $this->later)->andReturn(DriverAvailability::Unknown);
    foreach ([$this->date, $this->later] as $date) {
        $this->postJson($this->url, [...$this->payload, 'schedule_date' => $date])->assertUnprocessable()->assertJsonValidationErrors('driver_id');
    }
    $this->assertDatabaseHas('iomdms.vehicles', ['vehicle_id' => $this->vehicle, 'status' => 'available']);
    expect((new DriverAvailabilityLookup)->forDate($this->driver->getKey(), $this->date))->toBe(DriverAvailability::Unknown);
    DB::table('iomdms.driver_leave_requests')->insert(['delivery_staff_id' => $this->driver->getKey(), 'start_date' => $this->date, 'end_date' => $this->date, 'status' => 'approved']);
    expect((new DriverAvailabilityLookup)->forDate($this->driver->getKey(), $this->date))->toBe(DriverAvailability::Unavailable);
    $noVehicle = journeyStaff('delivery_staff', 'delivery_staff');
    $unavailable = journeyStaff('delivery_staff', 'delivery_staff');
    journeyVehicle($unavailable, 'unavailable');
    $inactive = journeyStaff('delivery_staff', 'delivery_staff', identity: ['account_status' => 'deactivated']);
    $staff = journeyStaff('delivery_staff', 'delivery_staff', staff: 'inactive');
    $unverified = journeyStaff('delivery_staff', 'delivery_staff', identity: ['email_verified_at' => null]);
    foreach ([$inactive, $staff, $unverified] as $driver) {
        journeyVehicle($driver);
    }
    foreach ([$noVehicle, $unavailable, $inactive, $staff, $unverified, User::factory()->create(['role' => 'delivery_staff'])] as $driver) {
        $this->postJson($this->url, [...$this->payload, 'driver_id' => $driver->getKey()])->assertUnprocessable()->assertJsonValidationErrors('driver_id');
    }
    $this->postJson($this->url, [...$this->payload, 'availability' => 'available'])->assertUnprocessable()->assertJsonValidationErrors('availability');
    $this->getJson(route('supervisor.journeys.options', ['route_id' => $this->route, 'date' => $this->date]))
        ->assertOk()->assertJsonCount(3)->assertJsonFragment(['availability' => 'unavailable'])->assertJsonFragment(['vehicleStatus' => 'unavailable']);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('cross-zone Driver and vehicle conflicts and route dates obey status and in-progress semantics', function () {
    $this->actingAs($this->actor);
    $otherRoute = journeyReadyRoute($this->otherZone, $this->worker);
    $second = journeyStaff('delivery_staff', 'delivery_staff');
    $secondVehicle = journeyVehicle($second);
    $foreignDriver = journeyStaff('delivery_staff', 'delivery_staff', ['zone_id' => $this->otherZone]);
    journeyVehicle($foreignDriver);
    $this->postJson($this->url, [...$this->payload, 'driver_id' => $foreignDriver->getKey()])
        ->assertUnprocessable()->assertJsonValidationErrors('driver_id');
    $row = DB::table('iomdms.route_assignments')->insertGetId([
        'route_id' => $otherRoute, 'vehicle_id' => $this->vehicle, 'delivery_staff_id' => $this->driver->getKey(),
        'schedule_date' => $this->date, 'status' => 'completed', 'started_at' => now(), 'finished_at' => now(),
    ], 'assign_id');
    $this->postJson($this->url, $this->payload)->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    DB::table('iomdms.route_assignments')->where('assign_id', $row)->update(['delivery_staff_id' => $second->getKey()]);
    $this->postJson($this->url, $this->payload)->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    DB::table('iomdms.route_assignments')->where('assign_id', $row)->update(['delivery_staff_id' => $this->driver->getKey(), 'finished_at' => null, 'status' => 'in_progress']);
    $this->postJson($this->url, [...$this->payload, 'schedule_date' => $this->later])->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    DB::table('iomdms.route_assignments')->where('assign_id', $row)->update(['status' => 'cancelled']);
    $this->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $this->postJson($this->url, [...$this->payload, 'driver_id' => $second->getKey()])->assertUnprocessable()->assertJsonValidationErrors('schedule_date');
    $this->post($this->url, [...$this->payload, 'driver_id' => $second->getKey(), 'schedule_date' => $this->later])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.route_assignments', ['route_id' => $this->route, 'schedule_date' => $this->later, 'vehicle_id' => $secondVehicle]);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
});

test('edit and cancellation protect immutable fields, stale versions and historical records', function () {
    $this->actingAs($this->actor)->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $id = DB::table('iomdms.route_assignments')->sole()->assign_id;
    $second = journeyStaff('delivery_staff', 'delivery_staff');
    $vehicle = journeyVehicle($second);
    $edit = route('supervisor.journeys.update', $id);
    $cancel = route('supervisor.journeys.cancel', $id);
    $version = journeyVersion($id);
    $payload = ['version' => $version, 'driver_id' => $second->getKey(), 'schedule_date' => $this->later];
    $this->patchJson($edit, [...$payload, 'route_id' => $this->route])->assertUnprocessable()->assertJsonValidationErrors('route_id');
    $this->patch($edit, ['version' => $version, 'driver_id' => $this->driver->getKey(), 'schedule_date' => $this->date])->assertSessionHasNoErrors();
    expect(journeyVersion($id))->toBe($version);
    $this->patch($edit, $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $id, 'route_id' => $this->route, 'vehicle_id' => $vehicle, 'schedule_date' => $this->later]);
    $this->patchJson($edit, $payload)->assertUnprocessable()->assertJsonValidationErrors('version');
    $this->postJson($cancel, ['version' => journeyVersion($id)])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    app(DriverAvailabilityLookup::class)->shouldReceive('forDate')->with($second->getKey(), $this->later)->andReturn(DriverAvailability::Unknown);
    $this->patchJson($edit, [...$payload, 'version' => journeyVersion($id)])->assertUnprocessable()->assertJsonValidationErrors('driver_id');
    DB::table('iomdms.vehicles')->where('vehicle_id', $vehicle)->update(['status' => 'unavailable']);
    $this->post($cancel, ['version' => journeyVersion($id), 'confirmed' => true])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.route_assignments', ['assign_id' => $id, 'status' => 'cancelled', 'vehicle_id' => $vehicle, 'schedule_date' => $this->later]);
    foreach (['cancelled', 'in_progress', 'completed'] as $status) {
        DB::table('iomdms.route_assignments')->where('assign_id', $id)->update([
            'status' => $status, 'started_at' => $status === 'cancelled' ? null : now(), 'finished_at' => $status === 'completed' ? now() : null,
        ]);
        $this->patchJson($edit, [...$payload, 'version' => journeyVersion($id)])->assertUnprocessable()->assertJsonValidationErrors('journey');
        $this->postJson($cancel, ['version' => journeyVersion($id), 'confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('journey');
    }
    DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['status' => 'cancelled']);
    $this->post($this->url, [...$this->payload, 'schedule_date' => $this->later])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.audit_logs', 4);
    expect(DB::table('iomdms.audit_logs')->where('action', 'journey.cancelled')->count())->toBe(1);
});

test('linked records and assigned financial data protect edits and cancellation', function () {
    $this->actingAs($this->actor)->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $id = DB::table('iomdms.route_assignments')->sole()->assign_id;
    $edit = route('supervisor.journeys.update', $id);
    $cancel = route('supervisor.journeys.cancel', $id);
    DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['planned_dist_km' => 20]);
    $this->patchJson($edit, ['version' => journeyVersion($id), 'driver_id' => $this->driver->getKey(), 'schedule_date' => $this->later])->assertUnprocessable()->assertJsonValidationErrors('journey');
    DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['planned_dist_km' => null]);
    DB::table('iomdms.location_updates')->insert(['route_assignment_id' => $id, 'latitude' => 0, 'longitude' => 0, 'recorded_at' => now()]);
    $this->postJson($cancel, ['version' => journeyVersion($id), 'confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('journey');
    $this->assertDatabaseCount('iomdms.location_updates', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
});

test('transaction rolls back on audit failure across all actions and revoked sessions cannot write', function () {
    $this->actingAs($this->actor)->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $id = DB::table('iomdms.route_assignments')->sole()->assign_id;
    $version = journeyVersion($id);
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action NOT LIKE 'journey.%') NOT VALID");
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson($this->url, [...$this->payload, 'schedule_date' => $this->later]))->toThrow(QueryException::class);
    expect(fn () => $this->patchJson(route('supervisor.journeys.update', $id), ['version' => $version, 'driver_id' => $this->driver->getKey(), 'schedule_date' => $this->later]))->toThrow(QueryException::class);
    expect(fn () => $this->postJson(route('supervisor.journeys.cancel', $id), ['confirmed' => true, 'version' => $version]))->toThrow(QueryException::class);
    $this->withExceptionHandling()->withoutMiddleware(EnforceActiveAccountSession::class)
        ->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'revoked'])->postJson($this->url, $this->payload)->assertForbidden();
    $this->actor->forceFill(['account_status' => 'deactivated'])->save();
    $this->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => $this->actor->sessionFingerprint()])->postJson($this->url, $this->payload)->assertForbidden();
    $this->assertDatabaseCount('iomdms.route_assignments', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
    expect(journeyVersion($id))->toBe($version);
});

test('registry filters and paginates only authorized journeys', function () {
    $south = journeyReadyRoute($this->otherZone, $this->worker);
    foreach (range(0, 16) as $index) {
        DB::table('iomdms.route_assignments')->insert([
            'route_id' => $index === 16 ? $south : $this->route, 'delivery_staff_id' => $this->driver->getKey(),
            'vehicle_id' => $this->vehicle, 'schedule_date' => now()->addWeeks($index)->toDateString(),
            'status' => $index === 0 ? 'cancelled' : 'scheduled',
        ]);
    }
    $this->actingAs($this->actor)->get(route('supervisor.journeys.index', ['search' => 'fixture', 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->where('journeys.total', 16)->has('journeys.data', 1)->has('zones', 1));
    $this->get(route('supervisor.journeys.index', ['zone_id' => $this->otherZone]))->assertInertia(fn (Assert $page) => $page->where('journeys.total', 0));
    $this->get(route('supervisor.journeys.index', ['status' => 'cancelled', 'date' => $this->date]))
        ->assertInertia(fn (Assert $page) => $page->where('journeys.total', 1));
});
