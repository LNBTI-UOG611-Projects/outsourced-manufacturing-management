<?php

use App\Http\Controllers\Admin\AccountController;
use App\Manufacturing\WorkerQualifications;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

test('account qualification read endpoints require authentication without connecting to a database', function (string $uri) {
    DB::shouldReceive('connection')->never();

    $this->getJson($uri)->assertUnauthorized();
})->with([
    '/admin/user-accounts/00000000-0000-4000-8000-000000000001/qualifications',
    '/manager/staff-accounts/00000000-0000-4000-8000-000000000001/qualifications',
]);

test('qualification read routes retain role boundaries and mutations remain Supervisor only', function () {
    DB::shouldReceive('connection')->never();
    $routes = Route::getRoutes();

    foreach (['admin.accounts.qualifications' => 'admin', 'manager.staff-accounts.qualifications' => 'manager'] as $name => $role) {
        $route = $routes->getByName($name);
        expect($route)->not->toBeNull();
        expect($route->methods())->toBe(['GET', 'HEAD']);
        expect($route->gatherMiddleware())->toContain('auth', 'role:'.$role);
    }
    foreach (['supervisor.qualifications-capacity.store', 'supervisor.qualifications-capacity.update'] as $name) {
        expect($routes->getByName($name)->gatherMiddleware())->toContain('role:supervisor');
    }
});

test('Admin qualification reads reject inactive unverified or non-Admin actors before data access', function (string $role, string $status, ?string $verified) {
    DB::shouldReceive('connection')->never();
    $actor = (new User)->forceFill(['role' => $role, 'account_status' => $status, 'email_verified_at' => $verified]);
    $request = Request::create('/');
    $request->setUserResolver(fn () => $actor);

    try {
        (new AccountController)->qualifications($request, new User, app(WorkerQualifications::class));
        $this->fail('Unauthorized actor was allowed to read qualifications.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([
    ['manager', 'active', '2026-12-26 00:00:00'],
    ['admin', 'deactivated', '2026-12-26 00:00:00'],
    ['admin', 'active', null],
]);

test('Admin reads return qualified and disqualified capacities without mutation data or secrets', function () {
    DB::shouldReceive('connection')->never();
    $actor = (new User)->forceFill(['role' => 'admin', 'account_status' => 'active', 'email_verified_at' => '2026-12-26 00:00:00']);
    $worker = (new User)->forceFill(['user_id' => 'worker-one', 'role' => 'outside_worker']);
    $request = Request::create('/');
    $request->setUserResolver(fn () => $actor);
    $query = Mockery::mock(Builder::class);
    DB::shouldReceive('table')->once()->with('iomdms.worker_qualifications as skill')->andReturn($query);
    $query->shouldReceive('join')->once()->andReturnSelf();
    $query->shouldReceive('where')->once()->with('skill.outside_worker_id', 'worker-one')->andReturnSelf();
    $query->shouldReceive('orderBy')->twice()->andReturnSelf();
    $query->shouldReceive('get')->once()->andReturn(collect(array_map(fn (string $status) => (object) [
        'qualification_id' => $status, 'net_type_id' => 'net-one', 'type_name' => 'Synthetic NET',
        'weekly_capacity' => '25', 'status' => $status, 'net_type_status' => 'active',
    ], ['qualified', 'disqualified'])));

    $response = (new AccountController)->qualifications($request, $worker, app(WorkerQualifications::class));
    $data = $response->getData(true);

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private');
    expect($data['worker_id'])->toBe('worker-one');
    expect(array_column($data['qualifications'], 'status'))->toBe(['qualified', 'disqualified']);
    expect(array_column($data['qualifications'], 'weekly_capacity'))->toBe([25, 25]);
    expect($data['netTypes'])->toBe([]);
    expect(array_keys($data['qualifications'][0]))->toBe(['qualification_id', 'net_type_id', 'type_name', 'weekly_capacity', 'status', 'net_type_status']);
});

test('qualification reads reject non-Worker targets before querying', function () {
    DB::shouldReceive('connection')->never();
    $target = (new User)->forceFill(['role' => 'delivery_staff']);

    try {
        app(WorkerQualifications::class)->details($target);
        $this->fail('A non-Worker qualification lookup was allowed.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(404);
    }
});
