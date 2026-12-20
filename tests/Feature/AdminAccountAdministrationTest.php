<?php

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;

test('account zone filters use the selected driver or worker profile', function (string $role, string $table) {
    $admin = User::factory()->create(['role' => 'admin']);
    $matching = completedStaffTestUser($role);
    completedStaffTestUser($role);
    $zone = DB::table('iomdms.'.$table)->where('user_id', $matching->getKey())->value('zone_id');

    $this->actingAs($admin)->get(route('admin.accounts', ['role' => $role, 'zone_id' => $zone]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.zone_id', $zone)->has('accounts.data', 1)
        ->where('accounts.data.0.user_id', $matching->getKey()));

    $this->get(route('admin.accounts', ['role' => 'admin', 'zone_id' => $zone]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.zone_id', '')->has('accounts.data', 1)
        ->where('accounts.data.0.user_id', $admin->getKey()));
})->with([['delivery_staff', 'delivery_staff'], ['outside_worker', 'outside_workers']]);

test('supervisor account zone filtering includes only currently active assignments without duplicate cards', function () {
    legacyAssignmentConflicts();
    $admin = User::factory()->create(['role' => 'admin']);
    $manager = completedStaffTestUser('manager');
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Filter zone', 'delivery_day' => 1], 'zone_id');
    $matching = completedStaffTestUser('supervisor');
    foreach ([
        [$matching, 'active', now()->subDay(), null],
        [$matching, 'active', now()->subDays(2), null],
        [completedStaffTestUser('supervisor'), 'ended', now()->subDays(2), now()->subDay()],
        [completedStaffTestUser('supervisor'), 'active', now()->addDay(), null],
        [completedStaffTestUser('supervisor'), 'active', now()->subDays(2), now()->subDay()],
        [completedStaffTestUser('supervisor'), 'cancelled', now()->subDay(), null],
    ] as [$supervisor, $status, $from, $to]) {
        DB::table('iomdms.supervisor_zone_assignments')->insert([
            'manager_id' => $manager->getKey(), 'supervisor_id' => $supervisor->getKey(),
            'zone_id' => $zone, 'status' => $status, 'effective_from' => $from->toDateString(),
            'effective_to' => $to?->toDateString() ?? '2099-12-31', ...($status === 'cancelled' ? assignmentTestCancellation($manager->getKey(), $from->toDateString()) : []),
        ]);
    }

    $this->actingAs($admin)->get(route('admin.accounts', ['role' => 'supervisor', 'zone_id' => $zone]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('accounts.data', 1)->where('accounts.data.0.user_id', $matching->getKey()));
});

test('only active verified admins can list or write accounts', function () {
    $this->get(route('admin.accounts'))->assertRedirect(route('login'));
    $this->post(route('admin.accounts.store'), [])->assertRedirect(route('login'));

    foreach (['manager', 'supervisor', 'delivery_staff', 'outside_worker'] as $role) {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user)->get(route('admin.accounts'))->assertForbidden();
        $this->post(route('admin.accounts.store'), [])->assertForbidden();
    }

    $inactive = User::factory()->create(['role' => 'admin', 'account_status' => 'deactivated']);
    $this->actingAs($inactive)->get(route('admin.accounts'))->assertRedirect(route('login'));
    $this->post(route('admin.accounts.store'), [])->assertRedirect(route('login'));

    $unverified = User::factory()->unverified()->create(['role' => 'admin']);
    $this->actingAs($unverified)->get(route('admin.accounts'))->assertRedirect(route('verification.notice'));
});

test('account listing is paginated filtered and contains no secrets', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    User::factory()->count(17)->create(['role' => 'outside_worker']);
    $target = User::factory()->create(['name' => 'Specific Manager', 'email' => 'specific@example.test', 'role' => 'manager', 'account_status' => 'deactivated']);

    $this->actingAs($admin)->get(route('admin.accounts'))->assertInertia(fn (Assert $page) => $page
        ->component('admin/user-accounts')
        ->where('accounts.per_page', 15)
        ->has('accounts.data', 15)
        ->missing('accounts.data.0.password_hash'));

    $this->get(route('admin.accounts', ['search' => 'SPECIFIC@', 'role' => 'manager', 'status' => 'deactivated']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('accounts.data', 1)
            ->where('accounts.data.0.user_id', $target->user_id)
            ->missing('accounts.data.0.password_hash')
            ->missing('accounts.data.0.two_factor_secret'));
});

test('verification filters match card progress independently of account activation', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $complete = completedStaffTestUser('manager', ['account_status' => 'deactivated']);
    $pending = completedStaffTestUser('outside_worker');
    $pending->forceFill(['email_verified_at' => null])->saveOrFail();
    $this->actingAs($admin)->get(route('admin.accounts', ['status' => 'verified', 'role' => 'manager']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.total', 1)->where('accounts.data.0.user_id', $complete->user_id));
    $this->get(route('admin.accounts', ['status' => 'not_verified', 'role' => 'outside_worker']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.total', 1)->where('accounts.data.0.user_id', $pending->user_id));
    $this->get(route('admin.accounts', ['status' => 'active', 'role' => 'manager']))
        ->assertInertia(fn (Assert $page) => $page->where('accounts.total', 0));
    $this->get(route('admin.accounts', ['status' => 'deactivated', 'role' => 'manager']))
        ->assertInertia(fn (Assert $page) => $page->where('accounts.total', 1));
});

test('account cards report confirmed two factor status without sharing security secrets', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $user = User::factory()->create();
    foreach ([null, now()] as $confirmed) {
        $user->forceFill(['two_factor_secret' => encrypt('synthetic-test-secret'), 'two_factor_confirmed_at' => $confirmed])->saveOrFail();
        $this->actingAs($admin)->get(route('admin.accounts', ['search' => $user->email]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('accounts.data.0.two_factor_enabled', $confirmed !== null)
                ->missing('accounts.data.0.two_factor_secret')
                ->missing('accounts.data.0.two_factor_recovery_codes'));
    }
});

test('setup resend cooldown lasts three minutes and cannot be bypassed by another Admin', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->unverified()->create(['password_set_at' => null]);
    $url = route('admin.accounts.setup-link', $target);
    $this->actingAs($admin)->post($url)->assertRedirect(route('admin.accounts'));
    Notification::assertSentToTimes($target, ResetPassword::class, 1);
    $this->actingAs(User::factory()->create(['role' => 'admin']))->post($url)
        ->assertSessionHas('account_notice', 'Please wait three minutes before requesting another setup email.');
    Notification::assertSentToTimes($target, ResetPassword::class, 1);
    $this->travel(181)->seconds();
    $this->post($url)->assertRedirect(route('admin.accounts'));
    Notification::assertSentToTimes($target, ResetPassword::class, 2);
});

test('account cards expose current verification progress and protect private profile pictures', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $worker = completedStaffTestUser('outside_worker');
    $photo = route('admin.accounts.photo', $worker->user_id);
    $this->actingAs($worker)->get($photo)->assertForbidden();
    $this->actingAs($admin)->get($photo)->assertOk();
    $this->get(route('admin.accounts', ['search' => $worker->email]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('accounts.data.0.has_profile_photo', true)
            ->where('accounts.data.0.latitude', fn ($value) => (float) $value === 7.0)
            ->missing('accounts.data.0.password_hash'));
    $worker->forceFill(['profile_pic' => null])->saveOrFail();
    $this->get($photo)->assertNotFound();
});

test('creation records audit and sends password setup and verification links', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('admin.accounts.store'), [
        'confirmed' => true,
        'contact_no' => '0771234567',
        'nic' => '123456789V',
        'description' => 'Registration fixture',
        'name' => 'New Driver',
        'email' => 'newdriver@example.test',
        'role' => 'delivery_staff',
        'zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Registration zone', 'delivery_day' => 1], 'zone_id'),
        'vehicle_number' => 'REG-001',
        'licence_no' => 'DL-001',
    ])->assertRedirect(route('admin.accounts'))->assertSessionHasNoErrors();

    $account = User::query()->where('email', 'newdriver@example.test')->firstOrFail();
    expect($account->supportedRole()?->value)->toBe('delivery_staff')
        ->and($account->account_status)->toBe('active')
        ->and($account->email_verified_at)->toBeNull()
        ->and(Hash::check('password', $account->password_hash))->toBeFalse();
    Notification::assertSentTo($account, ResetPassword::class);
    Notification::assertNotSentTo($account, VerifyEmail::class);
    $this->assertDatabaseHas('iomdms.audit_logs', [
        'actor_user_id' => $admin->user_id,
        'action' => 'account.created',
        'entity_id' => $account->user_id,
    ]);
    $this->assertDatabaseHas('iomdms.company_staff', ['user_id' => $account->user_id, 'onboarding_status' => 'pending']);
    $this->assertDatabaseHas('iomdms.delivery_staff', ['user_id' => $account->user_id]);
    $this->assertDatabaseHas('iomdms.vehicles', ['owner_delivery_staff_id' => $account->user_id, 'number' => 'REG-001', 'status' => 'unavailable']);
});

test('a new account can establish a password through the existing broker and verifies ownership of the setup email', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->post(route('admin.accounts.store'), [
        'confirmed' => true,
        'contact_no' => '0771234567',
        'nic' => '123456789V',
        'description' => 'Registration fixture',
        'name' => 'New Worker',
        'email' => 'newworker@example.test',
        'role' => 'outside_worker',
        'zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Worker zone', 'delivery_day' => 1], 'zone_id'),
        'address' => 'Worker address',
    ])->assertSessionHasNoErrors();
    $account = User::query()->where('email', 'newworker@example.test')->firstOrFail();
    $this->post(route('logout'))->assertRedirect(route('login'));
    Notification::assertSentTo($account, ResetPassword::class, function (ResetPassword $notification) use ($account): bool {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $account->email,
            'password' => 'NewStrongPassword123!',
            'password_confirmation' => 'NewStrongPassword123!',
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();

        return true;
    });
    expect(Hash::check('NewStrongPassword123!', $account->fresh()->password_hash))->toBeTrue()
        ->and($account->fresh()->email_verified_at)->not->toBeNull()
        ->and($account->fresh()->password_set_at)->not->toBeNull();
});

test('creation validates role length and case insensitive email uniqueness', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    User::factory()->create(['email' => 'Existing@Example.test']);
    $this->actingAs($admin)->post(route('admin.accounts.store'), [
        'confirmed' => true,
        'contact_no' => '0771234567',
        'nic' => '123456789V',
        'description' => 'Registration fixture',
        'name' => 'Invalid',
        'email' => 'EXISTING@example.test',
        'role' => 'manager',
    ])->assertSessionHasErrors('email');
    $this->post(route('admin.accounts.store'), [
        'confirmed' => true,
        'contact_no' => '0771234567',
        'nic' => '123456789V',
        'description' => 'Registration fixture',
        'name' => str_repeat('x', 161),
        'email' => str_repeat('e', 250).'@example.test',
        'role' => 'unknown',
    ])->assertSessionHasErrors(['name', 'email', 'role']);
});

test('a broker delivery failure leaves an audited account and shows a retry notice', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    Password::shouldReceive('broker')->once()->andThrow(new RuntimeException('Synthetic delivery failure'));
    $this->actingAs($admin)->post(route('admin.accounts.store'), [
        'confirmed' => true,
        'contact_no' => '0771234567',
        'nic' => '123456789V',
        'description' => 'Registration fixture',
        'name' => 'Pending Invite',
        'email' => 'pending@example.test',
        'role' => 'supervisor',
    ])->assertRedirect(route('admin.accounts'))->assertSessionHas('account_notice', 'Account saved, but setup email delivery failed. Retry from the account list.');
    $account = User::query()->where('email', 'pending@example.test')->firstOrFail();
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'account.created', 'entity_id' => $account->user_id]);
});

test('editing changes identity and requires reverification only for a changed email', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $account = User::factory()->create(['role' => 'manager']);
    $this->actingAs($admin)->put(route('admin.accounts.update', $account), [
        'name' => 'Renamed Manager',
        'email' => $account->email,
        'role' => 'admin',
    ])->assertRedirect(route('admin.accounts'));
    expect($account->fresh()->email_verified_at)->not->toBeNull()
        ->and($account->fresh()->supportedRole()?->value)->toBe('manager');

    $this->put(route('admin.accounts.update', $account), [
        'name' => 'Renamed Manager',
        'email' => 'changed@example.test',
    ])->assertRedirect(route('admin.accounts'));
    expect($account->fresh()->email_verified_at)->toBeNull();
    Notification::assertSentTo($account, VerifyEmail::class);
    $this->assertDatabaseHas('iomdms.audit_logs', ['action' => 'account.updated', 'entity_id' => $account->user_id]);
});

test('cross-role and inactive admins cannot edit or resend account invitations', function () {
    $account = User::factory()->unverified()->create();
    $payload = ['name' => 'Unauthorized', 'email' => $account->email];
    foreach (['manager', 'supervisor', 'delivery_staff', 'outside_worker'] as $role) {
        $other = User::factory()->create(['role' => $role]);
        $this->actingAs($other)->put(route('admin.accounts.update', $account), $payload)->assertForbidden();
        $this->post(route('admin.accounts.setup-link', $account))->assertForbidden();
    }
    $inactiveAdmin = User::factory()->create(['role' => 'admin', 'account_status' => 'deactivated']);
    $this->actingAs($inactiveAdmin)->put(route('admin.accounts.update', $account), $payload)->assertRedirect(route('login'));
    $this->post(route('admin.accounts.setup-link', $account))->assertRedirect(route('login'));
    expect($account->fresh()->name)->not->toBe('Unauthorized');
});

test('email conflict on edit and audit failure cannot persist an account', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $account = User::factory()->create(['email' => 'first@example.test']);
    User::factory()->create(['email' => 'second@example.test']);
    $this->actingAs($admin)->put(route('admin.accounts.update', $account), [
        'name' => 'First',
        'email' => 'SECOND@example.test',
    ])->assertSessionHasErrors('email');
    expect($account->fresh()->email)->toBe('first@example.test');

    DB::statement("ALTER TABLE iomdms.audit_logs ADD CHECK (action <> 'account.created') NOT VALID");
    $this->withoutExceptionHandling();
    $failed = false;
    try {
        $this->post(route('admin.accounts.store'), [
            'confirmed' => true,
            'contact_no' => '0771234567',
            'nic' => '123456789V',
            'description' => 'Registration fixture',
            'name' => 'Rollback',
            'email' => 'rollback@example.test',
            'role' => 'manager',
        ]);
    } catch (Throwable) {
        $failed = true;
    }
    expect($failed)->toBeTrue()
        ->and(User::query()->where('email', 'rollback@example.test')->exists())->toBeFalse();
});

test('locked Admin identity edit rejects an admitted session revoked before the write', function (string $event) {
    $actor = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create();
    $this->actingAs($actor)->withoutMiddleware(EnforceActiveAccountSession::class);

    if ($event === 'reactivation') {
        DB::table('iomdms.audit_logs')->insert([
            'action' => 'account.deactivated', 'entity_type' => 'system_users', 'entity_id' => $actor->getKey(),
        ]);
    } else {
        $actor->forceFill(['password_hash' => 'changed-test-password'])->saveOrFail();
    }

    $this->putJson(route('admin.accounts.update', $target), ['name' => 'Blocked edit', 'email' => $target->email])
        ->assertForbidden();
    expect($target->fresh()->name)->toBe($target->name);
    $this->assertDatabaseMissing('iomdms.audit_logs', ['action' => 'account.updated', 'entity_id' => $target->getKey()]);
})->with(['reactivation', 'password change']);

test('setup resend from an admitted but revoked Admin session cannot issue credentials', function () {
    Notification::fake();
    $actor = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->unverified()->create();
    $this->actingAs($actor)->withoutMiddleware(EnforceActiveAccountSession::class);

    $actor->forceFill(['password_hash' => 'replacement-test-password'])->saveOrFail();

    $this->postJson(route('admin.accounts.setup-link', $target))->assertForbidden();
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $target->email]);
    Notification::assertNothingSent();
});
