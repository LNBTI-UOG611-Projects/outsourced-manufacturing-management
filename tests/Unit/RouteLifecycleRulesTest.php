<?php

use App\Distribution\RouteLifecycleRules;
use App\Distribution\SupervisorRoutePlanning;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

test('only proposed routes can be approved or cancelled before activity', function () {
    $assignment = (object) ['status' => 'scheduled'];
    foreach ([['proposed', 'approve'], ['proposed', 'cancel']] as [$status, $action]) {
        RouteLifecycleRules::authorizeTransition($status, $action, [$assignment], false);
    }
    expect(true)->toBeTrue();
});

test('cancelled routes are terminal and approval cannot be repeated', function (string $status, string $action) {
    expect(fn () => RouteLifecycleRules::authorizeTransition($status, $action, [(object) ['status' => 'scheduled']], false))
        ->toThrow(ValidationException::class);
})->with([['cancelled', 'approve'], ['cancelled', 'cancel'], ['approved', 'approve'], ['approved', 'cancel'], ['rejected', 'approve'], ['proposed', 'invalid']]);

test('journey activity or dependencies blocks both route lifecycle actions', function (string $action, object $assignment, bool $dependencies) {
    expect(fn () => RouteLifecycleRules::authorizeTransition('proposed', $action, [$assignment], $dependencies))->toThrow(ValidationException::class);
})->with([
    ['cancel', (object) ['status' => 'in_progress'], false],
    ['cancel', (object) ['status' => 'completed'], false],
    ['cancel', (object) ['status' => 'scheduled', 'started_at' => '2026-12-28 08:00:00+05:30'], false],
    ['cancel', (object) ['status' => 'scheduled', 'actual_dist_km' => 0], false],
    ['cancel', (object) ['status' => 'scheduled', 'payable_dist_km' => 0], false],
    ['cancel', (object) ['status' => 'scheduled'], true],
    ['approve', (object) ['status' => 'scheduled'], true],
]);

test('all assignments are checked and approval requires at least one scheduled journey', function () {
    expect(fn () => RouteLifecycleRules::authorizeTransition('approved', 'cancel', [(object) ['status' => 'scheduled'], (object) ['status' => 'in_progress']], false))->toThrow(ValidationException::class);
    expect(fn () => RouteLifecycleRules::authorizeTransition('proposed', 'approve', [(object) ['status' => 'cancelled']], false))->toThrow(ValidationException::class);
    expect(fn () => RouteLifecycleRules::authorizeTransition('proposed', 'approve', [], false))->toThrow(ValidationException::class);
});

test('unauthorized actors cannot enter the lifecycle write transaction', function () {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => User::factory()->make(['role' => 'delivery_staff', 'email_verified_at' => null, 'password_set_at' => null]));
    expect(fn () => app(SupervisorRoutePlanning::class)->transition($request, 'unused', 'approve'))->toThrow(HttpException::class);
});

test('cancellation needs a nonblank reason before any mutation', function (array $payload) {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/', 'POST', $payload);
    $request->setUserResolver(fn () => User::factory()->make(['role' => 'supervisor', 'email_verified_at' => null, 'password_set_at' => null]));
    expect(fn () => app(SupervisorRoutePlanning::class)->transition($request, 'unused', 'cancel'))->toThrow(ValidationException::class);
})->with([[['reason' => '']], [['reason' => '   ']], [['reason' => str_repeat('x', 1001)]]]);
