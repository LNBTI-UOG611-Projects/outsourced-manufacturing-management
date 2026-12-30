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

test('approval requires complete matching individual NETs while a quantity-only plan is not ready', function (string $status, int $quantity, int $items, int $matching, bool $ready) {
    expect(RouteLifecycleRules::stockReadyForApproval($status, $quantity, $items, $matching))->toBe($ready);
})->with([
    ['planned', 20, 0, 0, false], ['planned', 20, 20, 20, false], ['nets_assigned', 20, 20, 20, true],
    ['nets_assigned', 20, 19, 19, false], ['nets_assigned', 20, 21, 20, false], ['nets_assigned', 20, 20, 19, false],
    ['nets_assigned', 0, 0, 0, false], ['in_progress', 20, 20, 20, false], ['completed', 20, 20, 20, false], ['cancelled', 20, 20, 20, false],
]);

test('Proposed structural edits permit an unused scheduled assignment with road-preview distance', function () {
    RouteLifecycleRules::authorizeStructuralEdit('proposed', [(object) ['status' => 'scheduled', 'planned_dist_km' => 12.5]], false);
    expect(true)->toBeTrue();
});

test('structural editing rejects approved cancelled or operational routes', function (string $routeStatus, string $journeyStatus, bool $history) {
    expect(fn () => RouteLifecycleRules::authorizeStructuralEdit($routeStatus, [(object) ['status' => $journeyStatus]], $history))
        ->toThrow(ValidationException::class);
})->with([['approved', 'scheduled', false], ['cancelled', 'scheduled', false], ['proposed', 'in_progress', false], ['proposed', 'completed', false], ['proposed', 'cancelled', false], ['proposed', 'scheduled', true]]);

test('every execution and confirmed-distance field prevents structural editing', function (string $field) {
    expect(fn () => RouteLifecycleRules::authorizeStructuralEdit('proposed', [(object) ['status' => 'scheduled', $field => 'recorded']], false))
        ->toThrow(ValidationException::class);
})->with([...RouteLifecycleRules::PROTECTED_FIELDS, 'driver_agreement_id']);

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
