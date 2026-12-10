<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

dataset('dashboard roles', [
    ['admin', 'admin'], ['manager', 'manager'], ['supervisor', 'supervisor'],
    ['delivery_staff', 'driver'], ['outside_worker', 'worker'],
]);

test('verified users are redirected to their role dashboard', function (string $role, string $page) {
    $user = User::factory()->create(['role' => $role]);
    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route($page.'.dashboard'));
})->with('dashboard roles');

test('each role can access only its own dashboard', function (string $role, string $page) {
    $user = User::factory()->create(['role' => $role]);
    if ($role === 'delivery_staff') {
        DB::table('iomdms.company_staff')->insert(['user_id' => $user->getKey(), 'employee_code' => 'ROLE-DRIVER', 'status' => 'active']);
        DB::table('iomdms.delivery_staff')->insert(['user_id' => $user->getKey()]);
    }
    $this->actingAs($user)->get(route($page.'.dashboard'))->assertOk()
        ->assertInertia(fn (Assert $response) => $response->component($page.'/dashboard')->where('auth.user.user_id', $user->user_id)->where('auth.user.role', $role));
    foreach (['admin', 'manager', 'supervisor', 'driver', 'worker'] as $otherPage) {
        if ($otherPage !== $page) {
            $this->get(route($otherPage.'.dashboard'))->assertForbidden();
        }
    }
})->with('dashboard roles');

test('guests cannot access protected dashboards', function (string $role, string $page) {
    $this->get(route($page.'.dashboard'))->assertRedirect(route('login'));
})->with('dashboard roles');

test('unverified users must verify before dashboard access', function (string $role, string $page) {
    $user = User::factory()->unverified()->create(['role' => $role]);
    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $this->get(route($page.'.dashboard'))->assertRedirect(route('verification.notice'));
})->with('dashboard roles');

test('invalid roles are denied without an enum conversion exception', function ($role) {
    $this->withoutMiddleware(EnforceActiveAccountSession::class);
    $user = User::factory()->make();
    $attributes = $user->getAttributes();
    $attributes['role'] = $role;
    $user->setRawAttributes($attributes);
    $this->actingAs($user)->get(route('dashboard'))->assertForbidden();
    foreach (['admin', 'manager', 'supervisor', 'driver', 'worker'] as $page) {
        $this->get(route($page.'.dashboard'))->assertForbidden();
    }
})->with(['unsupported', '', null]);

test('role enum preserves database values and serialized identity', function () {
    $user = User::factory()->create(['role' => UserRole::Driver]);
    expect($user->fresh()->role)->toBe(UserRole::Driver);
    $serialized = $user->fresh()->toArray();
    expect($serialized['user_id'])->toBe($user->user_id)
        ->and($serialized['role'])->toBe('delivery_staff')
        ->and($serialized)->not->toHaveKeys(['id', 'created_at', 'updated_at', 'password_hash', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes']);
});

test('password login keeps the Fortify dashboard handoff for each role', function (string $role, string $page) {
    $user = User::factory()->create(['role' => $role]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    $this->get('/dashboard')->assertRedirect(route($page.'.dashboard'));
})->with('dashboard roles');
