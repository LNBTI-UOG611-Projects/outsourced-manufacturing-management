<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;

test('authenticated users cannot switch accounts through stale login pages', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = User::factory()->create(['role' => 'manager']);
    $this->actingAs($admin)->get(route('login'))->assertRedirect('/dashboard');
    $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($admin);
    $this->get('/dashboard')->assertRedirect(route('admin.dashboard'));
});

test('new login ignores another roles intended dashboard and rotates session', function () {
    $manager = User::factory()->create(['role' => 'manager']);
    $this->get(route('login'));
    $oldSession = session()->getId();
    $this->withSession(['url.intended' => route('admin.dashboard')])->post(route('login.store'), ['email' => $manager->email, 'password' => 'password'])->assertRedirect('/dashboard')->assertSessionMissing('url.intended');
    expect(session()->getId())->not->toBe($oldSession);
    $this->get('/dashboard')->assertRedirect(route('manager.dashboard'));
    $this->get(route('admin.dashboard'))->assertForbidden();
});

test('logout invalidates session data and prevents later protected access', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $this->actingAs($user)->withSession(['sensitive_marker' => 'old-account']);
    $oldToken = session()->token();
    $this->post(route('logout'))->assertRedirect(route('home'))->assertSessionMissing('sensitive_marker');
    $this->assertGuest();
    expect(session()->token())->not->toBe($oldToken);
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
});

test('logout and login as another role shares only the new identity', function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = User::factory()->create(['role' => 'manager']);
    $this->actingAs($admin)->post(route('logout'));
    $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($manager);
    $this->get(route('manager.dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.user_id', $manager->user_id)->where('auth.user.role', 'manager'));
    $this->get(route('admin.dashboard'))->assertForbidden();
});

test('authentication pages disable response caching and clear history at identity changes', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $this->actingAs($user)->get(route('admin.dashboard'))->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-store, private');
    $this->post(route('logout'));
    $response = $this->get(route('login'))->assertOk();
    expect($response->viewData('page')['clearHistory'])->toBeTrue()
        ->and($response->viewData('page')['encryptHistory'])->toBeTrue();
});

test('session status exposes only the current identity without caching', function () {
    $this->getJson(route('session.status'))->assertExactJson(['identity' => null]);
    $user = User::factory()->create(['role' => 'manager']);
    $this->actingAs($user)->getJson(route('session.status'))
        ->assertExactJson(['identity' => $user->user_id.':manager'])
        ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-store, private');
});

test('dashboard refresh preserves the authenticated account', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $this->actingAs($user)->get(route('admin.dashboard'))->assertOk();
    $this->get(route('admin.dashboard'))->assertOk();
    $this->assertAuthenticatedAs($user);
});

test('remember me issues a cookie that logout expires', function () {
    $user = User::factory()->create();
    $cookie = auth()->guard('web')->getRecallerName();
    $response = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => true])->assertCookie($cookie);
    $this->withCookie($cookie, $response->getCookie($cookie)->getValue())->post(route('logout'))->assertCookieExpired($cookie);
    $this->assertGuest();
});

test('password confirmation preserves its legitimate intended destination', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['url.intended' => route('security.edit')])
        ->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertRedirect(route('security.edit'));
});

test('two factor login requires a valid code and establishes the correct identity', function () {
    $secret = 'JBSWY3DPEHPK3PXP';
    $user = User::factory()->create([
        'role' => 'manager',
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-test-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    $this->postJson(route('two-factor.login.store'), ['code' => 'invalid'])->assertUnprocessable();
    $this->assertGuest();
    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->post(route('two-factor.login.store'), ['code' => $code])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    $this->get('/dashboard')->assertRedirect(route('manager.dashboard'));
});

test('recovery login replaces the used recovery code', function () {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-test-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-test-code'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->recoveryCodes())->not->toContain('recovery-test-code');
});
