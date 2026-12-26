<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Manufacturing\WorkerQualifications;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

function profileReadRequest(User $user): Request
{
    $request = Request::create('/settings/profile?worker_id=another-worker');
    $request->headers->set('X-Inertia', 'true');
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => $user);

    return $request;
}

function profileReadQuery(string $table, string $column, string $userId, ?object $row, bool $joined = false): void
{
    $query = Mockery::mock(Builder::class);
    DB::shouldReceive('table')->once()->with($table)->andReturn($query);
    if ($joined) {
        $query->shouldReceive('join')->once()->andReturnSelf();
    }
    $query->shouldReceive('where')->once()->with($column, $userId)->andReturnSelf();
    $query->shouldReceive('first')->once()->andReturn($row);
}

test('each role uses the existing self-profile response with own fields and Worker-only qualifications', function (string $role) {
    DB::shouldReceive('connection')->never();
    $id = 'authenticated-'.$role;
    $user = (new User)->forceFill(['user_id' => $id, 'role' => $role, 'name' => 'Synthetic Viewer', 'email' => 'viewer@example.test',
        'profile_pic' => null, 'account_status' => 'active', 'email_verified_at' => '2026-12-26 00:00:00', 'password_set_at' => '2026-12-26 00:00:00']);
    profileReadQuery('iomdms.company_staff', 'user_id', $id, (object) ['employee_code' => 'TEST-01', 'contact_no' => null, 'nic' => null]);
    if ($role === 'outside_worker') {
        profileReadQuery('iomdms.outside_workers as worker', 'worker.user_id', $id, (object) ['address' => 'Fictional address', 'latitude' => 7, 'longitude' => 80, 'zone_name' => 'Test zone'], true);
        $query = Mockery::mock(Builder::class);
        DB::shouldReceive('table')->once()->with('iomdms.worker_qualifications as skill')->andReturn($query);
        $query->shouldReceive('join')->once()->andReturnSelf();
        $query->shouldReceive('where')->once()->with('skill.outside_worker_id', $id)->andReturnSelf();
        $query->shouldReceive('orderBy')->twice()->andReturnSelf();
        $query->shouldReceive('get')->once()->andReturn(collect([(object) [
            'qualification_id' => 'skill-one', 'net_type_id' => 'net-one', 'weekly_capacity' => '25', 'status' => 'qualified', 'type_name' => 'Actual NET', 'net_type_status' => 'active',
        ]]));
    }
    if ($role === 'delivery_staff') {
        profileReadQuery('iomdms.delivery_staff as driver', 'driver.user_id', $id, (object) ['licence_no' => 'TEST-LICENCE', 'zone_name' => 'Test zone'], true);
    }
    $request = profileReadRequest($user);

    $response = (new ProfileController)->edit($request, app(WorkerQualifications::class))->toResponse($request);
    $page = $response->getData(true);

    expect($page['component'])->toBe('settings/profile');
    expect($page['props']['staff']['employee_code'])->toBe('TEST-01');
    expect($page['props']['worker'] !== null)->toBe($role === 'outside_worker');
    expect($page['props']['driver'] !== null)->toBe($role === 'delivery_staff');
    if ($role === 'outside_worker') {
        expect($page['props']['qualifications'])->toHaveCount(1);
        expect($page['props']['qualifications'][0])->toMatchArray(['type_name' => 'Actual NET', 'weekly_capacity' => 25, 'status' => 'qualified']);
    } else {
        expect($page['props']['qualifications'])->toBeNull();
    }
    expect($page['props'])->not->toHaveKey('password_hash');
})->with(['admin', 'manager', 'supervisor', 'delivery_staff', 'outside_worker']);

test('profile refresh reads latest saved Worker capacities without caching or a target-user parameter', function () {
    DB::shouldReceive('connection')->never();
    $worker = (new User)->forceFill(['user_id' => 'current-worker', 'role' => 'outside_worker']);
    $query = Mockery::mock(Builder::class);
    DB::shouldReceive('table')->twice()->with('iomdms.worker_qualifications as skill')->andReturn($query);
    $query->shouldReceive('join')->twice()->andReturnSelf();
    $query->shouldReceive('where')->twice()->with('skill.outside_worker_id', 'current-worker')->andReturnSelf();
    $query->shouldReceive('orderBy')->times(4)->andReturnSelf();
    $query->shouldReceive('get')->twice()->andReturn(collect([(object) ['qualification_id' => 'skill', 'net_type_id' => 'net', 'weekly_capacity' => 20, 'status' => 'qualified', 'type_name' => 'Test NET', 'net_type_status' => 'active']]),
        collect([(object) ['qualification_id' => 'skill', 'net_type_id' => 'net', 'weekly_capacity' => 30, 'status' => 'disqualified', 'type_name' => 'Test NET', 'net_type_status' => 'active']]));
    $reader = app(WorkerQualifications::class);

    $before = $reader->details($worker);
    $after = $reader->details($worker);

    expect($before['qualifications'][0]['weekly_capacity'])->toBe(20);
    expect($after['qualifications'][0])->toMatchArray(['weekly_capacity' => 30, 'status' => 'disqualified']);
});

test('My Profile requires authentication and exposes no per-Worker profile route', function () {
    DB::shouldReceive('connection')->never();

    $this->getJson('/settings/profile')->assertUnauthorized();
    $this->getJson('/settings/profile/00000000-0000-4000-8000-000000000001')->assertNotFound();
});
