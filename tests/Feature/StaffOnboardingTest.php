<?php

use App\Actions\WriteStaffProfile;
use App\Models\User;
use App\UserRole;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
});

function registrationPayload(string $role): array
{
    $payload = ['name' => 'Registered staff', 'email' => $role.'@example.test', 'role' => $role, 'confirmed' => true, 'contact_no' => '0771234567', 'nic' => $role === 'manager' ? '123456789V' : '987654321V', 'description' => 'Registration fixture'];
    if (in_array($role, ['outside_worker', 'delivery_staff'], true)) {
        $payload['zone_id'] = DB::table('iomdms.zones')->insertGetId([
            'zone_name' => 'Registration zone', 'delivery_day' => 1,
        ], 'zone_id');
    }
    if ($role === 'outside_worker') {
        $payload['address'] = 'Registered location';
    }
    if ($role === 'delivery_staff') {
        $payload += ['vehicle_number' => ' ds-001 ', 'licence_no' => 'DL-001'];
    }

    return $payload;
}

test('staff register and complete onboarding through their actual routes', function (string $role, string $table, string $prefix, string $dashboard) {
    Notification::fake();
    Storage::fake('local');
    $admin = User::factory()->create(['role' => 'admin']);
    $payload = registrationPayload($role);
    $this->actingAs($admin)->post(route('admin.accounts.store'), $payload)
        ->assertRedirect(route('admin.accounts'))->assertSessionHasNoErrors();
    $user = User::query()->where('email', $payload['email'])->firstOrFail();
    $staff = DB::table('iomdms.company_staff')->where('user_id', $user->user_id)->sole();
    expect($staff->employee_code)->toMatch('/^'.$prefix.'\d{6,}$/')
        ->and($staff->onboarding_status)->toBe('pending')
        ->and($user->password_set_at)->toBeNull()
        ->and($user->email_verified_at)->toBeNull();
    $this->assertDatabaseHas('iomdms.'.$table, ['user_id' => $user->user_id]);
    $this->assertDatabaseHas('iomdms.audit_logs', ['actor_user_id' => $admin->user_id, 'entity_id' => $user->user_id, 'action' => 'account.created']);
    if ($role === 'delivery_staff') {
        $this->assertDatabaseHas('iomdms.delivery_staff', ['user_id' => $user->user_id, 'zone_id' => $payload['zone_id']]);
        $this->assertDatabaseHas('iomdms.vehicles', ['owner_delivery_staff_id' => $user->user_id, 'number' => 'DS-001', 'status' => 'unavailable']);
    }

    $token = Notification::sent($user, ResetPassword::class)->sole()->token;
    Notification::assertNotSentTo($user, VerifyEmail::class);
    $password = 'LocalFeatureTestPassword123!';
    $reset = ['email' => $user->email, 'password' => $password, 'password_confirmation' => $password];
    $this->post(route('logout'));
    $this->post(route('password.update'), [...$reset, 'token' => 'invalid'])->assertSessionHasErrors('email');
    $this->post(route('password.update'), [...$reset, 'token' => $token])->assertRedirect(route('login'))->assertSessionHasNoErrors();
    expect($user->fresh()->password_set_at)->not->toBeNull();
    $this->post(route('password.update'), [...$reset, 'token' => $token])->assertSessionHasErrors('email');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertRedirect('/dashboard');
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route($dashboard))->assertOk();
    expect($user->fresh()->profile_pic)->toBeNull();
    if ($role === 'outside_worker') {
        $this->assertDatabaseHas('iomdms.outside_workers', ['user_id' => $user->user_id, 'latitude' => null, 'longitude' => null]);
    }
    $this->get(route('admin.accounts'))->assertForbidden();
    $this->postJson(route('onboarding.upload'), ['user_id' => $admin->user_id])
        ->assertUnprocessable()->assertJsonValidationErrors(['user_id', 'photo']);
    $this->post(route('onboarding.complete'))->assertRedirect(route('dashboard'));
    $this->postJson(route('onboarding.upload'), ['photo' => UploadedFile::fake()->create('photo.svg', 1, 'image/svg+xml')])
        ->assertUnprocessable()->assertJsonValidationErrors('photo');
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII=');
    $this->post(route('onboarding.upload'), ['photo' => UploadedFile::fake()->createWithContent('profile.png', $image)])
        ->assertRedirect()->assertSessionHasNoErrors();
    Storage::disk('local')->assertExists($user->fresh()->profile_pic);
    $this->get(route('onboarding.photo'))->assertOk();

    if ($role === 'outside_worker') {
        $this->post(route('onboarding.complete'))->assertRedirect(route('dashboard'));
        $this->postJson(route('onboarding.location'), ['user_id' => $admin->user_id, 'latitude' => 7, 'longitude' => 80])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson(route('onboarding.location'), ['latitude' => 7])->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->postJson(route('onboarding.location'), ['latitude' => 91, 'longitude' => 80])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->post(route('onboarding.location'), ['latitude' => 7, 'longitude' => 80])->assertRedirect()->assertSessionHasNoErrors();
    } else {
        $this->postJson(route('onboarding.location'), ['latitude' => 7, 'longitude' => 80])->assertForbidden();
    }

    $this->post(route('onboarding.complete'))->assertRedirect(route('dashboard'));
    $staff = DB::table('iomdms.company_staff')->where('user_id', $user->user_id)->sole();
    expect($staff->onboarding_status)->toBe('completed')->and($staff->onboarding_completed_at)->not->toBeNull();
    $this->get(route($dashboard))->assertOk();
})->with([
    ['manager', 'managers', 'MGR', 'manager.dashboard'],
    ['supervisor', 'supervisors', 'SP', 'supervisor.dashboard'],
    ['outside_worker', 'outside_workers', 'OW', 'worker.dashboard'],
    ['delivery_staff', 'delivery_staff', 'DS', 'driver.dashboard'],
]);

test('staff registration rejects duplicate or irrelevant inputs and rolls back failed vehicle writes', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin);
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Vehicle zone', 'delivery_day' => 1], 'zone_id');
    $manager = registrationPayload('manager');
    $this->post(route('admin.accounts.store'), $manager)->assertSessionHasNoErrors();
    $this->postJson(route('admin.accounts.store'), [...$manager, 'email' => 'another@example.test', 'zone_id' => $zone])
        ->assertUnprocessable()->assertJsonValidationErrors(['nic', 'zone_id']);
    $this->postJson(route('admin.accounts.store'), [...$manager, 'role' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('role');
    $driver = registrationPayload('delivery_staff');
    $this->postJson(route('admin.accounts.store'), [...$driver, 'zone_id' => fake()->uuid()])->assertUnprocessable()->assertJsonValidationErrors('zone_id');
    DB::statement("ALTER TABLE iomdms.vehicles ADD CONSTRAINT testing_reject_vehicle CHECK (number <> 'DS-001')");
    $this->post(route('admin.accounts.store'), $driver)->assertServerError();
    $this->assertDatabaseMissing('iomdms.system_users', ['email' => $driver['email']]);
    $this->assertDatabaseCount('iomdms.company_staff', 1);
    $this->assertDatabaseCount('iomdms.delivery_staff', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
});

test('employee code allocation is distinct across overlapping PostgreSQL transactions and survives rollback', function () {
    $first = DB::connection();
    $settings = $first->getConfig();
    config(['database.connections.employee_code_peer' => $settings]);
    $second = DB::connection('employee_code_peer');

    try {
        expect($first->scalar('SELECT current_database()'))->toBe('iomdms_test')
            ->and($second->scalar('SELECT current_database()'))->toBe('iomdms_test')
            ->and($first->scalar('SELECT pg_backend_pid()'))->not->toBe($second->scalar('SELECT pg_backend_pid()'));
        expect($first->transactionLevel())->toBeGreaterThan(0);
        $peerPdo = $second->getPdo();
        $peerPdo->beginTransaction();
        try {
            $codeA = WriteStaffProfile::allocateEmployeeCode($first, UserRole::Manager);
            $codeB = WriteStaffProfile::allocateEmployeeCode($second, UserRole::Manager);
            expect($codeA)->toMatch('/^MGR\d{6,}$/')->not->toBe($codeB);
        } finally {
            $peerPdo->rollBack();
        }
        expect(WriteStaffProfile::allocateEmployeeCode($first, UserRole::Manager))
            ->not->toBe($codeA)->not->toBe($codeB);
    } finally {
        DB::purge('employee_code_peer');
    }
});

test('registration requires a complete role payload and rejects an existing vehicle before committing', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    $driver = completedStaffTestUser('delivery_staff');
    DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $driver->user_id)->update(['number' => 'DS-001']);
    $this->actingAs($admin);
    $payload = registrationPayload('delivery_staff');
    $this->postJson(route('admin.accounts.store'), [...$payload, 'vehicle_status' => 'available'])
        ->assertUnprocessable()->assertJsonValidationErrors('vehicle_status');
    $this->postJson(route('admin.accounts.store'), $payload)->assertUnprocessable()
        ->assertJsonValidationErrors('vehicle_number');
    unset($payload['vehicle_number'], $payload['zone_id'], $payload['confirmed'], $payload['contact_no'], $payload['nic'], $payload['description'], $payload['licence_no']);
    $this->postJson(route('admin.accounts.store'), $payload)->assertUnprocessable()
        ->assertJsonValidationErrors(['vehicle_number', 'zone_id', 'confirmed', 'contact_no', 'nic', 'licence_no']);
    $this->assertDatabaseMissing('iomdms.system_users', ['email' => $payload['email']]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    Notification::assertNothingSent();
});

test('a failed subtype insert rolls back identity and profile before any invitation', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => 'admin']);
    DB::statement('ALTER TABLE iomdms.managers ADD CONSTRAINT testing_reject_subtype CHECK (false)');
    $payload = registrationPayload('manager');
    $this->actingAs($admin)->post(route('admin.accounts.store'), $payload)->assertServerError();
    $this->assertDatabaseMissing('iomdms.system_users', ['email' => $payload['email']]);
    $this->assertDatabaseCount('iomdms.company_staff', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    Notification::assertNothingSent();
});

test('staff can use their workspace while profile verification remains pending and finish it through My Profile', function () {
    Storage::fake('local');
    $worker = completedStaffTestUser('outside_worker');
    $worker->forceFill(['profile_pic' => null])->saveOrFail();
    DB::table('iomdms.outside_workers')->where('user_id', $worker->user_id)
        ->update(['latitude' => null, 'longitude' => null]);
    $this->actingAs($worker)->get(route('worker.dashboard'))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('auth.user.account_verification_required', true));
    $this->get(route('profile.edit'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hasPhoto', false)->has('worker.zone_name'));
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII=');
    $this->post(route('onboarding.upload'), ['photo' => UploadedFile::fake()->createWithContent('profile.png', $image)])
        ->assertSessionHasNoErrors();
    $this->get(route('worker.dashboard'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.account_verification_required', true));
    $this->post(route('onboarding.location'), ['latitude' => 7, 'longitude' => 80])->assertSessionHasNoErrors();
    $this->get(route('worker.dashboard'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.account_verification_required', false));
});

test('every role requires a stored profile photo for account verification without blocking its workspace', function (string $role, string $dashboard) {
    Storage::fake('local');
    $user = $role === 'admin'
        ? User::factory()->create(['role' => $role])
        : completedStaffTestUser($role);
    $user->forceFill(['profile_pic' => null])->saveOrFail();

    $this->actingAs($user)->get(route($dashboard))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.account_verification_required', true));
    $this->get(route('profile.edit'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hasPhoto', false));

    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII=');
    $this->post(route('onboarding.upload'), ['photo' => UploadedFile::fake()->createWithContent('profile.png', $image)])
        ->assertSessionHasNoErrors();
    $this->get(route('onboarding.photo'))->assertOk();
    $this->get(route($dashboard))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.account_verification_required', false));
})->with([
    ['admin', 'admin.dashboard'],
    ['manager', 'manager.dashboard'],
    ['supervisor', 'supervisor.dashboard'],
    ['delivery_staff', 'driver.dashboard'],
    ['outside_worker', 'worker.dashboard'],
]);
