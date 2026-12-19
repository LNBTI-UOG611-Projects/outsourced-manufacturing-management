<?php

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
});

test('authenticated users cannot switch accounts through stale login pages', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = completedStaffTestUser('manager');
    $this->actingAs($admin)->get(route('login'))->assertRedirect('/dashboard');
    $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($admin);
    $this->get('/dashboard')->assertRedirect(route('admin.dashboard'));
});

test('new login ignores another roles intended dashboard and rotates session', function () {
    $manager = completedStaffTestUser('manager');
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
    $this->post(route('logout'))->assertRedirect(route('login'))->assertSessionMissing('sensitive_marker');
    $this->assertGuest();
    expect(session()->token())->not->toBe($oldToken);
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
});

test('logout and login as another role shares only the new identity', function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = completedStaffTestUser('manager');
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
    $user = completedStaffTestUser('manager');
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
    $user = completedStaffTestUser('manager', [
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

test('an authenticated session without its fingerprint is denied', function () {
    $user = completedStaffTestUser('manager');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
    session()->forget('account_session_fingerprint');

    $this->get(route('manager.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('ordinary logout does not invalidate another existing session', function () {
    $user = completedStaffTestUser('manager');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password', 'remember' => true]);
    $otherSessionFingerprint = session('account_session_fingerprint');

    $this->post(route('logout'))->assertRedirect(route('login'));
    $this->actingAs($user)->withSession(['account_session_fingerprint' => $otherSessionFingerprint])
        ->get(route('manager.dashboard'))->assertOk();
});

test('password change revokes another session while retaining the current session', function () {
    $user = completedStaffTestUser('manager');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $oldFingerprint = session('account_session_fingerprint');
    $resetToken = Password::broker()->createToken($user);

    $this->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'NewPassword123!',
        'password_confirmation' => 'NewPassword123!',
    ])->assertSessionHasNoErrors();
    expect(Password::broker()->tokenExists($user, $resetToken))->toBeFalse();
    $this->get(route('manager.dashboard'))->assertOk();

    $this->actingAs($user)->withSession(['account_session_fingerprint' => $oldFingerprint])
        ->get(route('manager.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'NewPassword123!'])->assertRedirect('/dashboard');
});

test('deactivation during a two factor challenge prevents sign in', function () {
    $secret = 'JBSWY3DPEHPK3PXP';
    $user = completedStaffTestUser('manager', [
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['unused-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $user->forceFill(['account_status' => 'deactivated'])->saveOrFail();

    $this->post(route('two-factor.login.store'), [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertRedirect(route('login'));
    $this->assertGuest();
    expect($user->fresh()->recoveryCodes())->toContain('unused-recovery-code');
});

test('a pending two factor challenge expires when the first factor security state changes', function (string $event) {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['pending-test-recovery'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $password = 'password';
    if ($event === 'reactivation') {
        $user->forceFill(['account_status' => 'deactivated'])->saveOrFail();
        DB::table('iomdms.audit_logs')->insert([
            'action' => 'account.deactivated',
            'entity_type' => 'system_users',
            'entity_id' => $user->getKey(),
        ]);
        $user->forceFill(['account_status' => 'active'])->saveOrFail();
    } elseif ($event === 'password reset') {
        $password = 'ResetTestPassword123!';
        app(ResetUserPassword::class)->reset($user, [
            'password' => $password, 'password_confirmation' => $password,
        ]);
    } else {
        $password = 'changed-test-password';
        $user->forceFill(['password_hash' => $password])->saveOrFail();
    }

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'pending-test-recovery'])
        ->assertRedirect(route('login'))->assertSessionMissing('login.id')
        ->assertSessionMissing('pending_two_factor_fingerprint');
    $this->assertGuest();
    expect($user->fresh()->recoveryCodes())->toContain('pending-test-recovery');

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
        ->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'pending-test-recovery'])
        ->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
})->with(['reactivation', 'password change', 'password reset']);
