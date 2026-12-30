<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function stopsFixtureUser(string $role, string $subtype, array $profile = [], array $account = [], string $staffStatus = 'active'): User
{
    $user = User::factory()->create(['role' => $role, ...$account]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $user->getKey(), 'employee_code' => (string) Str::uuid(), 'onboarding_status' => $staffStatus === 'active' ? 'completed' : 'pending', 'onboarding_completed_at' => $staffStatus === 'active' ? now() : null]);
    giveStaffTestPhoto($user);
    DB::table("iomdms.$subtype")->insert(['user_id' => $user->getKey(), ...$profile]);

    return $user;
}

function stopsFixtureRoute(string $zone, string $status = 'proposed'): string
{
    return DB::table('iomdms.routes')->insertGetId([
        'zone_id' => $zone, 'route_name' => 'Stop fixture', 'status' => $status,
        'generated_at' => '2026-12-10 08:00:00+00', 'optimization_status' => 'optimized', 'estimated_duration_min' => 31,
    ], 'route_id');
}

function stopsFixtureVersion(string $route): string
{
    return DB::table('iomdms.routes')->where('route_id', $route)->selectRaw('xmin::text as version')->first()->version;
}

function stopsFixtureRows(string $route): array
{
    return DB::table('iomdms.route_stops')->where('route_id', $route)->orderBy('stop_sequence')->get()->all();
}

beforeEach(function () {
    $this->zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'North'], 'zone_id');
    $this->otherZone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'South'], 'zone_id');
    $this->supervisor = stopsFixtureUser('supervisor', 'supervisors');
    $this->manager = stopsFixtureUser('manager', 'managers');
    $this->assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'supervisor_id' => $this->supervisor->getKey(), 'manager_id' => $this->manager->getKey(), 'zone_id' => $this->zone,
        'status' => 'active', 'effective_from' => now()->toDateString(), 'effective_to' => '2099-12-31',
    ], 'assignment_id');
    $this->route = stopsFixtureRoute($this->zone);
    $this->url = route('supervisor.routes.stops', $this->route);
    $this->workerProfile = ['zone_id' => $this->zone, 'address' => 'Registered address', 'latitude' => 0, 'longitude' => 79.3];
    $this->worker = stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile);
});

test('route detail and writes enforce role and current zone scopes', function () {
    $other = stopsFixtureRoute($this->otherZone);
    $managerUrl = route('manager.routes.stops', $other);
    $otherUrl = route('supervisor.routes.stops', $other);
    $payload = ['version' => stopsFixtureVersion($this->route), 'workers' => [$this->worker->getKey()]];
    $this->getJson($this->url)->assertUnauthorized();
    $this->putJson($this->url, $payload)->assertUnauthorized();
    foreach (['admin', 'delivery_staff', 'outside_worker'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]));
        $this->getJson($this->url)->assertForbidden();
        $this->getJson($managerUrl)->assertForbidden();
        $this->putJson($this->url, $payload)->assertForbidden();
    }
    $this->actingAs($this->manager)->get($managerUrl)
        ->assertInertia(fn (Assert $page) => $page->component('manager/route-stops')->has('workers', 0));
    $this->putJson($this->url, $payload)->assertForbidden();
    $this->actingAs($this->supervisor)->get($this->url)
        ->assertInertia(fn (Assert $page) => $page->component('supervisor/route-stops')->where('readOnlyReason', null));
    $this->getJson($otherUrl)->assertNotFound();
    $this->putJson($otherUrl, $payload)->assertNotFound();
    $this->getJson(route('supervisor.routes.stops', 'bad'))->assertNotFound();
    foreach ([
        ['status' => 'active', 'effective_from' => now()->addDay()->toDateString(), 'effective_to' => '2099-12-31'],
        ['status' => 'active', 'effective_from' => now()->subDays(2)->toDateString(), 'effective_to' => now()->subDay()->toDateString()],
        ['status' => 'cancelled'],
    ] as $change) {
        DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->update(($change['status'] ?? '') === 'cancelled' ? assignmentTestCancellation() : $change);
        $this->getJson($this->url)->assertNotFound();
        $this->putJson($this->url, $payload)->assertNotFound();
    }
    DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment)->delete();
    $this->putJson($this->url, $payload)->assertNotFound();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('only eligible new workers are selectable and accepted', function () {
    $worker = $this->worker->getKey();
    $missing = stopsFixtureUser('outside_worker', 'outside_workers', ['zone_id' => $this->zone, 'address' => 'No coordinates'])->getKey();
    $restricted = [
        stopsFixtureUser('outside_worker', 'outside_workers', [...$this->workerProfile, 'zone_id' => $this->otherZone])->getKey(),
        stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile, ['account_status' => 'deactivated'])->getKey(),
        stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile, ['email_verified_at' => null])->getKey(),
        stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile, [], 'inactive')->getKey(),
        stopsFixtureUser('delivery_staff', 'outside_workers', $this->workerProfile)->getKey(),
        User::factory()->create(['role' => 'outside_worker'])->getKey(),
        (string) Str::uuid(),
    ];
    $this->actingAs($this->supervisor)->get($this->url)
        ->assertInertia(fn (Assert $page) => $page->has('workers', 2));
    $payload = ['version' => stopsFixtureVersion($this->route), 'workers' => [$worker, $missing]];
    foreach ($restricted as $id) {
        $this->putJson($this->url, [...$payload, 'workers' => [$id]])->assertUnprocessable()->assertJsonValidationErrors('workers');
    }
    foreach ([['bad'], [$worker, strtoupper($worker)], ['nested' => $worker], [['id' => $worker]]] as $invalid) {
        $this->putJson($this->url, [...$payload, 'workers' => $invalid])->assertUnprocessable();
    }
    foreach (['latitude', 'longitude', 'address', 'stop_sequence', 'status'] as $field) {
        $this->putJson($this->url, [...$payload, $field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $this->put($this->url, $payload)->assertSessionHasNoErrors();
    $this->get($this->url)->assertInertia(fn (Assert $page) => $page
        ->where('stops.0.address', 'Registered address')->where('stops.0.latitude', fn ($value) => (float) $value === 0.0)
        ->where('stops.1.latitude', null)->where('stops.1.longitude', null)->has('workers', 0));
    $other = stopsFixtureRoute($this->zone);
    $this->put(route('supervisor.routes.stops', $other), ['version' => stopsFixtureVersion($other), 'workers' => [$worker]])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.route_stops', 3);
});

test('atomic saves preserve UUIDs and locations while ordering, invalidating metadata and auditing', function () {
    $a = $this->worker->getKey();
    $b = stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile)->getKey();
    $c = stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile)->getKey();
    $workers = DB::table('iomdms.outside_workers')->orderBy('user_id')->get()->all();
    $unrelated = stopsFixtureRoute($this->zone);
    $version = stopsFixtureVersion($this->route);
    $this->actingAs($this->supervisor)->put($this->url, ['version' => $version, 'workers' => []])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $this->route, 'optimization_status' => 'optimized']);
    expect(stopsFixtureVersion($this->route))->toBe($version);
    foreach ([[$a], [$a, $b, $c], [$c, $b, $a], [$c, $a], []] as $order) {
        DB::table('iomdms.routes')->where('route_id', $this->route)->update(['optimization_status' => 'optimized', 'estimated_duration_min' => 12, 'generated_at' => now()]);
        $beforeVersion = stopsFixtureVersion($this->route);
        $before = stopsFixtureRows($this->route);
        $this->put($this->url, ['version' => $beforeVersion, 'workers' => $order])->assertSessionHasNoErrors();
        $after = stopsFixtureRows($this->route);
        expect(array_column($after, 'outside_worker_id'))->toBe($order)
            ->and(array_column($after, 'stop_sequence'))->toBe(array_keys(array_combine(array_map(fn ($i) => $i + 1, array_keys($order)), $order)))
            ->and(stopsFixtureVersion($this->route))->not->toBe($beforeVersion);
        foreach ($after as $row) {
            $prior = array_column($before, 'stop_id', 'outside_worker_id');
            if (isset($prior[$row->outside_worker_id])) {
                expect($row->stop_id)->toBe($prior[$row->outside_worker_id]);
            }
        }
        $this->assertDatabaseHas('iomdms.routes', ['route_id' => $this->route, 'status' => 'proposed', 'optimization_status' => 'not_optimized', 'generated_at' => null, 'estimated_duration_min' => null]);
        $audit = DB::table('iomdms.audit_logs')->where('entity_id', $this->route)->get()->last();
        expect($audit->actor_user_id)->toBe($this->supervisor->getKey())->and($audit->action)->toBe('route.stops_updated')
            ->and(array_column(json_decode($audit->old_values, true)['stops'], 'stop_id'))->toBe(array_column($before, 'stop_id'))
            ->and(array_column(json_decode($audit->new_values, true)['stops'], 'stop_id'))->toBe(array_column($after, 'stop_id'));
        $this->putJson($this->url, ['version' => $beforeVersion, 'workers' => $order])->assertUnprocessable()->assertJsonValidationErrors('version');
    }
    expect(DB::table('iomdms.outside_workers')->orderBy('user_id')->get()->all())->toEqual($workers);
    $this->assertDatabaseCount('iomdms.audit_logs', 5);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $unrelated, 'optimization_status' => 'optimized']);
});

test('retained ineligible stops stay visible and are not implicitly removed', function () {
    $worker = $this->worker->getKey();
    DB::table('iomdms.route_stops')->insert(['route_id' => $this->route, 'outside_worker_id' => $worker, 'stop_sequence' => 1]);
    DB::table('iomdms.company_staff')->where('user_id', $worker)->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]);
    $second = stopsFixtureUser('outside_worker', 'outside_workers', $this->workerProfile)->getKey();
    $this->actingAs($this->supervisor)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('stops.0.eligible', false)->has('workers', 1));
    $this->put($this->url, ['version' => stopsFixtureVersion($this->route), 'workers' => [$second, $worker]])->assertSessionHasNoErrors();
    expect(array_column(stopsFixtureRows($this->route), 'outside_worker_id'))->toBe([$second, $worker]);
});

test('historical route statuses and journey activity make stops read-only', function (string $status) {
    $worker = $this->worker->getKey();
    DB::table('iomdms.route_stops')->insert(['route_id' => $this->route, 'outside_worker_id' => $worker, 'stop_sequence' => 1]);
    if (in_array($status, ['approved', 'cancelled'], true)) {
        DB::table('iomdms.routes')->where('route_id', $this->route)->update(['status' => $status]);
    } else {
        $driver = stopsFixtureUser('delivery_staff', 'delivery_staff', ['zone_id' => $this->zone]);
        $vehicle = DB::table('iomdms.vehicles')->insertGetId(['number' => 'S38-TEST', 'status' => 'available', 'owner_delivery_staff_id' => $driver->getKey()], 'vehicle_id');
        DB::table('iomdms.route_assignments')->insert([
            'route_id' => $this->route, 'vehicle_id' => $vehicle, 'delivery_staff_id' => $driver->getKey(),
            'schedule_date' => now()->toDateString(), 'status' => $status === 'assignment_cancelled' ? 'cancelled' : $status,
            'started_at' => in_array($status, ['in_progress', 'completed'], true) ? now() : null,
            'finished_at' => $status === 'completed' ? now() : null,
        ]);
        if ($status === 'scheduled') {
            DB::table('iomdms.route_stop_visits')->insert([
                'route_id' => $this->route,
                'route_assignment_id' => DB::table('iomdms.route_assignments')->where('route_id', $this->route)->value('assign_id'),
                'route_stop_id' => DB::table('iomdms.route_stops')->where('route_id', $this->route)->value('stop_id'),
                'status' => 'pending',
            ]);
        }
    }
    $before = stopsFixtureRows($this->route);
    $assignments = DB::table('iomdms.route_assignments')->get()->all();
    $this->actingAs($this->supervisor)->get($this->url)->assertInertia(fn (Assert $page) => $page->has('workers', 0)->has('stops', 1)->where('readOnlyReason', fn ($reason) => is_string($reason)));
    $this->putJson($this->url, ['version' => stopsFixtureVersion($this->route), 'workers' => []])->assertUnprocessable()->assertJsonValidationErrors('workers');
    expect(stopsFixtureRows($this->route))->toEqual($before)->and(DB::table('iomdms.route_assignments')->get()->all())->toEqual($assignments);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['approved', 'cancelled', 'scheduled', 'in_progress', 'completed', 'assignment_cancelled']);

test('audit failure rolls back stop changes and invalid actors cannot write', function () {
    $version = stopsFixtureVersion($this->route);
    $payload = ['version' => $version, 'workers' => [$this->worker->getKey()]];
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'route.stops_updated') NOT VALID");
    $this->actingAs($this->supervisor)->withoutExceptionHandling();
    expect(fn () => $this->putJson($this->url, $payload))->toThrow(QueryException::class);
    $this->withExceptionHandling()->withoutMiddleware(EnforceActiveAccountSession::class)
        ->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => 'revoked'])->putJson($this->url, $payload)->assertForbidden();
    $this->supervisor->forceFill(['account_status' => 'deactivated'])->save();
    $this->withSession([EnforceActiveAccountSession::FINGERPRINT_KEY => $this->supervisor->sessionFingerprint()])
        ->putJson($this->url, $payload)->assertForbidden();
    $this->assertDatabaseCount('iomdms.route_stops', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $this->assertDatabaseHas('iomdms.routes', ['route_id' => $this->route, 'optimization_status' => 'optimized']);
    expect(stopsFixtureVersion($this->route))->toBe($version);
});
