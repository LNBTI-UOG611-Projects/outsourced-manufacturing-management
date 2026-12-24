<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function workspaceDriver(array $values = [], string $staffStatus = 'active'): User
{
    $user = User::factory()->create(['role' => 'delivery_staff', ...$values]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $user->getKey(), 'employee_code' => (string) Str::uuid(), 'onboarding_status' => $staffStatus === 'active' ? 'completed' : 'pending', 'onboarding_completed_at' => $staffStatus === 'active' ? now() : null]);
    giveStaffTestPhoto($user);
    DB::table('iomdms.delivery_staff')->insert(['user_id' => $user->getKey(), 'zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => (string) Str::uuid(), 'delivery_day' => 4], 'zone_id')]);
    DB::table('iomdms.vehicles')->insert(['number' => (string) Str::uuid(), 'owner_delivery_staff_id' => $user->getKey(), 'status' => 'available']);

    return $user;
}

function workspaceJourney(User $driver, string $route, string $status, ?string $date = null): string
{
    return DB::table('iomdms.route_assignments')->insertGetId([
        'route_id' => $route, 'delivery_staff_id' => $driver->getKey(), 'schedule_date' => $date ?? now()->toDateString(), 'status' => $status,
        'vehicle_id' => DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $driver->getKey())->value('vehicle_id'),
        'started_at' => in_array($status, ['in_progress', 'completed'], true) ? now()->subHour() : null,
        'finished_at' => $status === 'completed' ? now() : null,
    ], 'assign_id');
}

beforeEach(function () {
    $this->driver = workspaceDriver();
    $this->other = workspaceDriver();
    $this->zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Fixture zone', 'delivery_day' => 4], 'zone_id');
    $this->route = DB::table('iomdms.routes')->insertGetId(['route_name' => 'Fixture route', 'zone_id' => $this->zone, 'status' => 'approved'], 'route_id');
});

test('only eligible verified Drivers may use any workspace endpoint', function () {
    $id = workspaceJourney($this->driver, $this->route, 'scheduled');
    $urls = [route('driver.dashboard'), route('driver.routes.index'), route('driver.routes.show', $id)];
    foreach ($urls as $url) {
        $this->getJson($url)->assertUnauthorized();
    }
    foreach (['admin', 'manager', 'supervisor', 'outside_worker', 'delivery_staff'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]));
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }
    foreach ([workspaceDriver(staffStatus: 'inactive'), workspaceDriver(['email_verified_at' => null])] as $user) {
        $this->actingAs($user);
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }
    $this->actingAs($this->driver);
    foreach ($urls as $url) {
        $this->get($url)->assertOk();
    }
    $this->getJson(route('driver.routes.show', 'malformed'))->assertNotFound();
    $this->getJson(route('driver.routes.show', (string) Str::uuid()))->assertNotFound();
    $this->putJson($urls[2])->assertMethodNotAllowed();
    $this->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'revoked'])->getJson($urls[1])->assertUnauthorized();
});

test('dashboard priorities and counts are scoped and use the application date', function () {
    $today = now()->toDateString();
    $now = workspaceJourney($this->driver, $this->route, 'scheduled');
    $next = workspaceJourney($this->driver, $this->route, 'scheduled', now()->addDay()->toDateString());
    workspaceJourney($this->driver, $this->route, 'scheduled', now()->subDay()->toDateString());
    workspaceJourney($this->driver, $this->route, 'completed');
    workspaceJourney($this->driver, $this->route, 'cancelled');
    workspaceJourney($this->other, $this->route, 'in_progress');
    $url = route('driver.dashboard');
    $this->actingAs($this->driver)->get($url)->assertInertia(fn (Assert $page) => $page->component('driver/dashboard')
        ->where('today', $today)->where('counts.today', 2)->where('counts.upcoming', 1)->where('counts.active', 0)
        ->where('priority.assign_id', $now)->where('upcoming.assign_id', $next));
    $active = workspaceJourney($this->driver, $this->route, 'in_progress', now()->subDay()->toDateString());
    workspaceJourney($this->driver, $this->route, 'in_progress');
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('priority.assign_id', $active)->where('counts.active', 2));
    $empty = workspaceDriver();
    $this->actingAs($empty)->get($url)->assertInertia(fn (Assert $page) => $page->where('priority', null)->where('counts.today', 0)->where('upcoming', null));
});

test('route-first registry filters personal approved journeys and ignores supplied Driver identifiers', function () {
    $first = null;
    foreach (range(1, 13) as $index) {
        $first ??= workspaceJourney($this->driver, $this->route, 'scheduled', now()->addDays($index)->toDateString());
        if ($index > 1) {
            workspaceJourney($this->driver, $this->route, 'scheduled', now()->addDays($index)->toDateString());
        }
    }
    foreach (['in_progress', 'completed', 'cancelled'] as $status) {
        workspaceJourney($this->driver, $this->route, $status);
    }
    $other = workspaceJourney($this->other, $this->route, 'cancelled');
    $url = route('driver.routes.index');
    $this->actingAs($this->driver)->get($url.'?week=all&driver_id='.$this->other->getKey())
        ->assertInertia(fn (Assert $page) => $page->component('driver/routes')->has('routes', 15)->where('selectedRoute', null)->has('stops', 0)->missing('filters.driver_id'));
    $this->get($url.'?week=all&assignment='.$first)->assertInertia(fn (Assert $page) => $page->where('selectedRoute.assign_id', $first));
    $this->getJson($url.'?week=bad&assignment=invalid')->assertUnprocessable()->assertJsonValidationErrors(['week', 'assignment']);
    $this->getJson(route('driver.routes.show', $other))->assertNotFound();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('detail uses the assigned vehicle and actual visit rows and suppresses historical location payloads', function () {
    $worker = User::factory()->create(['role' => 'outside_worker']);
    DB::table('iomdms.company_staff')->insert(['user_id' => $worker->getKey(), 'employee_code' => 'S40-TEST', 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->getKey(), 'zone_id' => $this->zone, 'address' => 'Private fixture address', 'latitude' => 0, 'longitude' => 79]);
    $stop = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $this->route, 'outside_worker_id' => $worker->getKey(), 'stop_sequence' => 2], 'stop_id');
    $id = workspaceJourney($this->driver, $this->route, 'in_progress');
    $other = workspaceJourney($this->other, $this->route, 'in_progress');
    DB::table('iomdms.route_stop_visits')->insert([
        ['route_assignment_id' => $id, 'route_id' => $this->route, 'route_stop_id' => $stop, 'status' => 'arrived', 'arrived_at' => now()],
        ['route_assignment_id' => $other, 'route_id' => $this->route, 'route_stop_id' => $stop, 'status' => 'skipped', 'arrived_at' => null],
    ]);
    $url = route('driver.routes.show', $id);
    $vehicle = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $this->driver->getKey())->value('number');
    $response = $this->actingAs($this->driver)->get($url);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    $response->assertInertia(fn (Assert $page) => $page->component('driver/route-details')
        ->where('journey.route_name', 'Fixture route')->where('journey.zone_name', 'Fixture zone')->where('journey.vehicle_number', $vehicle)
        ->where('journey.stop_count', 1)->where('journey.started_at', fn ($value) => is_string($value))->missing('journey.driver_agreement_id')
        ->where('stops.0.sequence', 2)->where('stops.0.latitude', 0)->where('stops.0.address', 'Private fixture address')
        ->where('stops.0.visitStatus', 'arrived')->where('stops.0.arrivedAt', fn ($value) => is_string($value))->missing('stops.0.email')
        ->where('warnings.0', 'The saved stop order is incomplete or out of sequence.'));
    foreach (['completed', 'cancelled'] as $status) {
        $past = workspaceJourney($this->driver, $this->route, $status);
        if ($status === 'cancelled') {
            $this->getJson(route('driver.routes.show', $past))->assertNotFound();

            continue;
        }
        $this->get(route('driver.routes.show', $past))->assertInertia(fn (Assert $page) => $page
            ->where('journey.status', $status)->where('stops.0.visitStatus', null)->where('stops.0.arrivedAt', null)
            ->missing('stops.0.address')->missing('stops.0.latitude')->missing('stops.0.longitude'))->assertDontSee('Private fixture address');
    }
    $this->assertDatabaseCount('iomdms.route_stop_visits', 2);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('reassignment changes fresh detail and dashboard visibility and cancellation stays with its recorded Driver', function () {
    $id = workspaceJourney($this->driver, $this->route, 'scheduled');
    $url = route('driver.routes.show', $id);
    $this->actingAs($this->driver)->get($url)->assertInertia(fn (Assert $page) => $page->where('warnings.0', 'This route has no saved stops.'));
    DB::table('iomdms.route_assignments')->where('assign_id', $id)->update([
        'delivery_staff_id' => $this->other->getKey(),
        'vehicle_id' => DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $this->other->getKey())->value('vehicle_id'),
    ]);
    $this->getJson($url)->assertNotFound();
    $this->get(route('driver.dashboard'))->assertInertia(fn (Assert $page) => $page->where('counts.today', 0));
    $this->get(route('driver.routes.index'))->assertInertia(fn (Assert $page) => $page->has('routes', 0)->where('selectedRoute', null));
    $this->actingAs($this->other)->get($url)->assertOk();
    DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['status' => 'cancelled']);
    $this->getJson($url)->assertNotFound();
});
