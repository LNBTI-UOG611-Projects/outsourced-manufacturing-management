<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

beforeEach(function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
});

function lifecyclePayload(string $expected = 'active', string $target = 'deactivated'): array
{
    return ['expected_status' => $expected, 'target_status' => $target, 'confirmed' => true, 'reason' => 'Access change approved by administration'];
}

test('staff profile state distinguishes account status from required subtype and staff status', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = User::factory()->create(['role' => 'manager']);
    $worker = User::factory()->create(['role' => 'outside_worker']);
    $driver = User::factory()->create(['role' => 'delivery_staff']);
    DB::table('iomdms.company_staff')->insert([
        ['user_id' => $manager->user_id, 'employee_code' => 'M-100', 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()],
        ['user_id' => $worker->user_id, 'employee_code' => 'W-100', 'onboarding_status' => 'pending', 'onboarding_completed_at' => null],
    ]);
    DB::table('iomdms.managers')->insert(['user_id' => $manager->user_id]);
    $zoneId = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Test zone', 'delivery_day' => 1], 'zone_id');
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->user_id, 'zone_id' => $zoneId, 'address' => 'Test location']);

    $rows = $this->actingAs($admin)->get(route('admin.accounts'))->viewData('page')['props']['accounts']['data'];
    $byId = collect($rows)->keyBy('user_id');
    expect($byId[$admin->user_id]['profile_state'])->toBe('not_required')
        ->and($byId[$manager->user_id]['profile_state'])->toBe('complete')
        ->and($byId[$driver->user_id]['profile_state'])->toBe('incomplete')
        ->and($byId[$worker->user_id]['profile_state'])->toBe('pending')
        ->and($byId[$worker->user_id]['worker_zone_name'])->toBe('Test zone');
});

test('only a verified active admin can change status with confirmation and reason', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create(['role' => 'delivery_staff']);
    $this->put(route('admin.accounts.status', $target), lifecyclePayload())->assertRedirect(route('login'));
    $manager = User::factory()->create(['role' => 'manager']);
    $this->actingAs($manager)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertForbidden();
    $this->actingAs($admin)->put(route('admin.accounts.status', $target), ['expected_status' => 'active', 'target_status' => 'deactivated'])->assertSessionHasErrors(['reason', 'confirmed']);
    expect($target->fresh()->account_status)->toBe('active');
});

test('deactivation and reactivation preserve identity and write non-secret audits', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create(['role' => 'delivery_staff']);
    $originalToken = $target->remember_token;
    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertSessionHasNoErrors();
    expect($target->fresh()->account_status)->toBe('deactivated')
        ->and($target->fresh()->remember_token)->not->toBe($originalToken);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'account.deactivated', 'actor_user_id' => $admin->user_id, 'entity_id' => $target->user_id]);
    $this->put(route('admin.accounts.status', $target), lifecyclePayload('deactivated', 'active'))->assertSessionHasNoErrors();
    expect($target->fresh()->account_status)->toBe('active')
        ->and($target->fresh()->user_id)->toBe($target->user_id);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'account.activated', 'entity_id' => $target->user_id]);
    $audit = DB::table('iomdms.audit_logs')->where('action', 'account.deactivated')->where('entity_id', $target->user_id)->first();
    expect($audit->new_values)->not->toContain('remember_token');
});

test('self-deactivation and stale repeated requests are rejected', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $otherAdmin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->put(route('admin.accounts.status', $admin), lifecyclePayload())->assertSessionHasErrors('target_status');
    $this->put(route('admin.accounts.status', $otherAdmin), lifecyclePayload())->assertSessionHasNoErrors();
    $this->put(route('admin.accounts.status', $otherAdmin), lifecyclePayload())->assertSessionHasErrors('target_status');
    expect(DB::table('iomdms.audit_logs')->where('action', 'account.deactivated')->where('entity_id', $otherAdmin->user_id)->count())->toBe(1);
});

test('deactivation removes reset tokens even if the account is later reactivated', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create();
    $broker = Password::broker();
    $token = $broker->createToken($target);

    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertSessionHasNoErrors();
    $this->put(route('admin.accounts.status', $target), lifecyclePayload('deactivated', 'active'))->assertSessionHasNoErrors();

    expect($broker->tokenExists($target, $token))->toBeFalse();
});

test('opposing admin deactivations leave at least one active admin', function () {
    $first = User::factory()->create(['role' => 'admin']);
    $second = User::factory()->create(['role' => 'admin']);
    $this->actingAs($first)->put(route('admin.accounts.status', $second), lifecyclePayload())->assertSessionHasNoErrors();
    $this->actingAs($second)->put(route('admin.accounts.status', $first), lifecyclePayload())->assertRedirect(route('login'));
    expect(User::query()->where('role', 'admin')->where('account_status', 'active')->count())->toBe(1)
        ->and($first->fresh()->account_status)->toBe('active');
});

test('lifecycle rejects an actor deactivated after initial authentication', function () {
    $actor = User::factory()->create(['role' => 'admin']);
    $otherAdmin = User::factory()->create(['role' => 'admin']);
    $target = completedStaffTestUser('manager');

    $this->actingAs($actor);
    DB::table('iomdms.system_users')->where('user_id', $actor->user_id)->update(['account_status' => 'deactivated']);
    $this->withoutMiddleware(EnforceActiveAccountSession::class)
        ->put(route('admin.accounts.status', $target), lifecyclePayload())
        ->assertForbidden();

    expect($target->fresh()->account_status)->toBe('active')
        ->and($otherAdmin->fresh()->account_status)->toBe('active')
        ->and(DB::table('iomdms.audit_logs')->where('action', 'account.deactivated')->count())->toBe(0);
});

test('revoked session cannot access protected pages or become valid after reactivation', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = completedStaffTestUser('manager');
    $this->actingAs($target)->get(route('manager.dashboard'))->assertOk();
    $oldFingerprint = session('account_session_fingerprint');
    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertSessionHasNoErrors();
    $this->actingAs($target)->withSession(['account_session_fingerprint' => $oldFingerprint])->get(route('manager.dashboard'))->assertRedirect(route('login'));
    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload('deactivated', 'active'))->assertSessionHasNoErrors();
    $this->actingAs($target)->withSession(['account_session_fingerprint' => $oldFingerprint])->get(route('manager.dashboard'))->assertRedirect(route('login'));
});

test('reactivating before an old session checks in does not restore that session', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = completedStaffTestUser('manager');
    $this->actingAs($target)->get(route('manager.dashboard'))->assertOk();
    $oldFingerprint = session('account_session_fingerprint');

    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertSessionHasNoErrors();
    $this->put(route('admin.accounts.status', $target), lifecyclePayload('deactivated', 'active'))->assertSessionHasNoErrors();

    $this->actingAs($target)->withSession(['account_session_fingerprint' => $oldFingerprint])
        ->get(route('manager.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => $target->email, 'password' => 'password'])->assertRedirect('/dashboard');
    $this->get(route('manager.dashboard'))->assertOk();
});

test('a remember me cookie issued before deactivation cannot sign in after reactivation', function () {
    $target = User::factory()->create(['role' => 'delivery_staff']);
    $admin = User::factory()->create(['role' => 'admin']);
    $recallerName = auth()->guard('web')->getRecallerName();
    $login = $this->post(route('login.store'), ['email' => $target->email, 'password' => 'password', 'remember' => true]);
    $oldCookie = $login->getCookie($recallerName)->getValue();

    $this->actingAs($admin)->put(route('admin.accounts.status', $target), lifecyclePayload())->assertSessionHasNoErrors();
    $this->put(route('admin.accounts.status', $target), lifecyclePayload('deactivated', 'active'))->assertSessionHasNoErrors();
    $this->post(route('logout'));

    $this->withCookie($recallerName, $oldCookie)->get(route('driver.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('responsibility lookup labels unresolved custody as unknown', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $driver = User::factory()->create(['role' => 'delivery_staff']);
    $this->actingAs($admin)->getJson(route('admin.accounts.responsibilities', $driver))
        ->assertOk()->assertJsonPath('warnings.0', 'Unresolved stock custody cannot be determined here; authorized operational staff must review handovers and discrepancies.');
});

test('worker stock commitments are reported without altering historical records', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $worker = User::factory()->create(['role' => 'outside_worker']);
    $zoneId = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Test zone', 'delivery_day' => 2], 'zone_id');
    DB::table('iomdms.company_staff')->insert(['user_id' => $worker->user_id, 'employee_code' => 'W-200', 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->user_id, 'zone_id' => $zoneId, 'address' => 'Test location']);
    $stockId = DB::table('iomdms.stocks')->insertGetId(['outside_worker_id' => $worker->user_id, 'week_start_date' => '2026-12-07', 'planned_quantity' => 3, 'status' => 'planned'], 'stock_id');
    $this->actingAs($admin)->getJson(route('admin.accounts.responsibilities', $worker))->assertJsonPath('warnings.0', '1 planned or in-progress stock commitment(s) require Supervisor review.');
    $this->put(route('admin.accounts.status', $worker), lifecyclePayload())->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stockId, 'outside_worker_id' => $worker->user_id, 'status' => 'planned']);
    $this->assertDatabaseHas('iomdms.company_staff', ['user_id' => $worker->user_id, 'onboarding_status' => 'completed']);
});

test('audit failure rolls back the status change', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $target = completedStaffTestUser('manager');
    $this->actingAs($admin)->get(route('admin.accounts'))->assertOk();
    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'account.deactivated') NOT VALID");
    $this->withoutExceptionHandling();
    try {
        $this->put(route('admin.accounts.status', $target), lifecyclePayload());
        test()->fail('Expected audit write failure');
    } catch (QueryException) {
        expect($target->fresh()->account_status)->toBe('active');
    }
});
