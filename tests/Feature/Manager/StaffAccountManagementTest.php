<?php

use App\Actions\StaffOnboarding;
use App\Distribution\TransferOperation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/RouteDeliveryFixtures.php';

beforeEach(function () {
    $this->manager = completedStaffTestUser('manager');
    $this->actingAs($this->manager);
});

function managerStaffStatus(string $from = 'active', string $to = 'deactivated'): array
{
    return ['expected_status' => $from, 'target_status' => $to, 'confirmed' => true, 'reason' => 'Confirmed staff access review.'];
}

test('Manager lists verified staff of each allowed role, including deactivated accounts', function (string $role, string $status) {
    $target = completedStaffTestUser($role, ['name' => 'Visible Staff', 'account_status' => $status]);
    completedStaffTestUser('admin');
    completedStaffTestUser('manager');
    $this->get(route('manager.staff-accounts.index'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('manager/staff-accounts')->where('accounts.total', 1)
        ->where('accounts.data.0.user_id', $target->getKey())->where('accounts.data.0.role', $role)
        ->where('accounts.data.0.account_status', $status)->where('accounts.data.0.has_profile_photo', true)
        ->has('roles', 3)->where('counts.statuses.all', 1)->where('counts.statuses.verified', 1)
        ->where('counts.roles.'.$role, 1)->missing('counts.roles.admin')->missing('counts.roles.manager')
        ->missing('accounts.data.0.password_hash')->missing('accounts.data.0.two_factor_secret'));
    $this->get(route('manager.staff-accounts.index', ['status' => 'not_verified']))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('accounts.total', 0)->where('counts.statuses.all', 1)->where('counts.statuses.not_verified', 0));
    $this->get(route('manager.staff-accounts.photo', $target))->assertOk()->assertHeader('cache-control', 'max-age=0, must-revalidate, no-store, private');
})->with(['supervisor', 'outside_worker', 'delivery_staff'])->with(['active', 'deactivated']);

test('incomplete staff identities are excluded from lists, photos, responsibility reads and writes with the required photo policy', function (string $missing, string $status) {
    config(['onboarding.profile_photo_required' => true]);
    $role = $missing === 'location' ? 'outside_worker' : 'supervisor';
    $target = completedStaffTestUser($role, ['account_status' => $status]);
    match ($missing) {
        'email' => $target->forceFill(['email_verified_at' => null])->save(),
        'password' => $target->forceFill(['password_set_at' => null])->save(),
        'photo' => $target->forceFill(['profile_pic' => null])->save(),
        'file' => Storage::disk('local')->delete(StaffOnboarding::photoPath($target)),
        'foreign photo' => $target->forceFill(['profile_pic' => completedStaffTestUser('manager')->profile_pic])->save(),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $target->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'subtype' => DB::table('iomdms.supervisors')->where('user_id', $target->getKey())->delete(),
        'location' => DB::table('iomdms.outside_workers')->where('user_id', $target->getKey())->update(['latitude' => null, 'longitude' => null]),
    };
    $this->get(route('manager.staff-accounts.index'))->assertInertia(fn (Assert $p) => $p->where('accounts.total', 0));
    $this->getJson(route('manager.staff-accounts.photo', $target))->assertNotFound();
    $this->getJson(route('manager.staff-accounts.responsibilities', $target))->assertNotFound();
    $this->putJson(route('manager.staff-accounts.status', $target), managerStaffStatus($status, $status === 'active' ? 'deactivated' : 'active'))->assertNotFound();
    expect($target->refresh()->account_status)->toBe($status);
})->with(['email', 'password', 'photo', 'file', 'foreign photo', 'onboarding', 'subtype', 'location'])->with(['active', 'deactivated']);

test('Admin and Manager UUIDs cannot be retrieved or changed through Manager staff endpoints', function (string $role) {
    $target = completedStaffTestUser($role);
    foreach (['photo', 'responsibilities'] as $action) {
        $this->getJson(route('manager.staff-accounts.'.$action, $target))->assertNotFound();
    }
    $this->putJson(route('manager.staff-accounts.status', $target), managerStaffStatus())->assertNotFound();
    expect($target->refresh()->account_status)->toBe('active');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['admin', 'manager']);

test('search, status, role and zone filters combine without broadening the verified scope', function () {
    $worker = completedStaffTestUser('outside_worker', ['name' => 'Ruwani %_Perera', 'account_status' => 'deactivated']);
    completedStaffTestUser('outside_worker', ['name' => 'Ruwani XYPerera']);
    completedStaffTestUser('supervisor', ['name' => 'Ruwani %_Perera']);
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $worker->getKey())->value('zone_id');
    $this->get(route('manager.staff-accounts.index', ['search' => '%_', 'role' => 'outside_worker', 'status' => 'deactivated', 'zone_id' => $zone]))
        ->assertInertia(fn (Assert $p) => $p->where('accounts.total', 1)->where('accounts.data.0.user_id', $worker->getKey()));
    $this->getJson(route('manager.staff-accounts.index', ['role' => 'admin']))->assertUnprocessable();
    $this->getJson(route('manager.staff-accounts.index', ['status' => 'not_verified']))->assertUnprocessable();
    $this->get(route('manager.staff-accounts.index', ['search' => '', 'role' => '', 'status' => '', 'zone_id' => '']))
        ->assertInertia(fn (Assert $p) => $p->where('filters.search', '')->where('filters.role', '')->where('filters.status', '')->where('filters.zone_id', ''));
});

test('eligible filtering happens before pagination and prevents hidden accounts affecting totals', function () {
    for ($i = 0; $i < 17; $i++) {
        $user = completedStaffTestUser('supervisor', ['name' => sprintf('Supervisor %02d', $i)]);
        if ($i === 3) {
            $user->forceFill(['profile_pic' => null])->save();
        }
    }
    $this->get(route('manager.staff-accounts.index'))->assertInertia(fn (Assert $p) => $p->where('accounts.total', 16)->has('accounts.data', 15)->where('accounts.last_page', 2));
    $this->get(route('manager.staff-accounts.index', ['page' => 2]))->assertInertia(fn (Assert $p) => $p->has('accounts.data', 1)->where('accounts.data.0.name', 'Supervisor 16'));
});

test('All roles can be filtered by zone using the correct relationship for each staff role', function () {
    $worker = completedStaffTestUser('outside_worker', ['name' => 'Zone staff Worker', 'account_status' => 'deactivated']);
    $zone = DB::table('iomdms.outside_workers')->where('user_id', $worker->getKey())->value('zone_id');
    $driver = completedStaffTestUser('delivery_staff', ['name' => 'Zone staff Driver']);
    DB::table('iomdms.delivery_staff')->where('user_id', $driver->getKey())->update(['zone_id' => $zone]);
    $supervisor = completedStaffTestUser('supervisor', ['name' => 'Zone staff Supervisor']);
    $assign = function (User $user, string $from, ?string $to = null, string $status = 'active') use ($zone): void {
        DB::table('iomdms.supervisor_zone_assignments')->insert([
            'manager_id' => $this->manager->getKey(), 'supervisor_id' => $user->getKey(), 'zone_id' => $zone,
            'effective_from' => $from, 'effective_to' => $to ?? '2099-12-31', 'status' => $status, ...($status === 'cancelled' ? assignmentTestCancellation($this->manager->getKey(), $from) : []),
        ]);
    };
    $assign($supervisor, now()->subDay()->toDateString(), now()->toDateString());
    $assign(completedStaffTestUser('supervisor'), now()->subDays(3)->toDateString(), now()->subDays(2)->toDateString());
    $assign(completedStaffTestUser('supervisor'), now()->addDay()->toDateString());
    $assign(completedStaffTestUser('supervisor'), now()->toDateString(), status: 'cancelled');
    completedStaffTestUser('supervisor');
    completedStaffTestUser('outside_worker');
    completedStaffTestUser('delivery_staff');
    $hidden = completedStaffTestUser('outside_worker');
    DB::table('iomdms.outside_workers')->where('user_id', $hidden->getKey())->update(['zone_id' => $zone]);
    $hidden->forceFill(['profile_pic' => null])->save();

    $this->get(route('manager.staff-accounts.index', ['role' => '', 'zone_id' => $zone]))
        ->assertInertia(fn (Assert $p) => $p->where('filters.role', '')->where('filters.zone_id', $zone)
            ->where('accounts.total', 3)->has('accounts.data', 3));
    foreach (['outside_worker' => $worker, 'delivery_staff' => $driver, 'supervisor' => $supervisor] as $role => $account) {
        $this->get(route('manager.staff-accounts.index', ['role' => $role, 'zone_id' => $zone]))
            ->assertInertia(fn (Assert $p) => $p->where('accounts.total', 1)->where('accounts.data.0.user_id', $account->getKey()));
    }
    $this->get(route('manager.staff-accounts.index', ['search' => 'Zone staff', 'status' => 'deactivated', 'zone_id' => $zone]))
        ->assertInertia(fn (Assert $p) => $p->where('accounts.total', 1)->where('accounts.data.0.user_id', $worker->getKey()));
});

test('Manager status changes preserve identity and history, revoke sessions and retain deactivated staff in the directory', function () {
    $target = completedStaffTestUser('outside_worker');
    $oldFingerprint = $target->sessionFingerprint();
    $before = (array) DB::table('iomdms.company_staff')->where('user_id', $target->getKey())->first();
    $oldRemember = $target->remember_token;
    Password::broker()->createToken($target);
    $this->put(route('manager.staff-accounts.status', $target), managerStaffStatus())->assertRedirect(route('manager.staff-accounts.index'))->assertSessionHasNoErrors();
    expect($target->refresh()->account_status)->toBe('deactivated')->and($target->remember_token)->not->toBe($oldRemember);
    $this->assertDatabaseMissing('public.password_reset_tokens', ['email' => $target->email]);
    $this->get(route('manager.staff-accounts.index'))->assertInertia(fn (Assert $p) => $p->where('accounts.total', 1)->where('accounts.data.0.account_status', 'deactivated'));
    $this->put(route('manager.staff-accounts.status', $target), managerStaffStatus('deactivated', 'active'))->assertSessionHasNoErrors();
    expect((array) DB::table('iomdms.company_staff')->where('user_id', $target->getKey())->first())->toBe($before);
    $this->assertDatabaseHas('iomdms.audit_logs', ['actor_user_id' => $this->manager->getKey(), 'entity_id' => $target->getKey(), 'action' => 'account.deactivated']);
    $this->assertDatabaseHas('iomdms.audit_logs', ['actor_user_id' => $this->manager->getKey(), 'entity_id' => $target->getKey(), 'action' => 'account.activated']);
    $this->actingAs($target)->withSession(['account_session_fingerprint' => $oldFingerprint])->get(route('worker.dashboard'))->assertRedirect(route('login'));
});

test('outstanding operational responsibilities are checked again at submission and block Manager deactivation', function (string $role) {
    $target = completedStaffTestUser($role);
    $this->getJson(route('manager.staff-accounts.responsibilities', $target))->assertOk()->assertJsonCount(0, 'warnings');
    if ($role === 'outside_worker') {
        DB::table('iomdms.stocks')->insert(['outside_worker_id' => $target->getKey(), 'week_start_date' => '2026-12-07', 'planned_quantity' => 1, 'status' => 'planned']);
    } elseif ($role === 'supervisor') {
        $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Assigned zone'], 'zone_id');
        DB::table('iomdms.supervisor_zone_assignments')->insert(['manager_id' => $this->manager->getKey(), 'supervisor_id' => $target->getKey(), 'zone_id' => $zone, 'status' => 'active', 'effective_from' => now()->toDateString(), 'effective_to' => '2099-12-31']);
    } else {
        $zone = DB::table('iomdms.delivery_staff')->where('user_id', $target->getKey())->value('zone_id');
        $vehicle = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $target->getKey())->value('vehicle_id');
        $route = DB::table('iomdms.routes')->insertGetId(['route_name' => 'Assigned route', 'zone_id' => $zone, 'status' => 'approved'], 'route_id');
        DB::table('iomdms.route_assignments')->insert(['route_id' => $route, 'delivery_staff_id' => $target->getKey(), 'vehicle_id' => $vehicle, 'schedule_date' => now()->toDateString(), 'status' => 'scheduled']);
    }
    $this->putJson(route('manager.staff-accounts.status', $target), managerStaffStatus())->assertUnprocessable()->assertJsonValidationErrors('target_status');
    expect($target->refresh()->account_status)->toBe('active');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['supervisor', 'outside_worker', 'delivery_staff']);

test('unresolved item custody blocks a Driver even after the route header is completed', function () {
    CarbonImmutable::setTestNow('2026-12-07T12:00:00+05:30');
    try {
        $f = routeDeliveryFixture(1);
        giveStaffTestPhoto($f['driver']);
        receiverVerifiedTransfer($f['supervisor']->getKey(), $f['journey'], null, $f['stock']->getKey(), (string) Str::uuid(), [$f['items'][0] => 'transferred'], null, TransferOperation::Dispatch);
        DB::table('iomdms.route_assignments')->where('assign_id', $f['journey'])->update(['status' => 'completed', 'finished_at' => '2026-12-07T12:01:00+05:30']);
        CarbonImmutable::setTestNow('2026-12-07T12:02:00+05:30');
        $this->putJson(route('manager.staff-accounts.status', $f['driver']), managerStaffStatus())->assertUnprocessable()->assertJsonValidationErrors('target_status');
        expect($f['driver']->refresh()->account_status)->toBe('active');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('eligibility is rechecked after a profile was previously viewed with the required photo policy', function () {
    config(['onboarding.profile_photo_required' => true]);
    $target = completedStaffTestUser('supervisor');
    $this->getJson(route('manager.staff-accounts.responsibilities', $target))->assertOk();
    Storage::disk('local')->delete(StaffOnboarding::photoPath($target));
    $this->putJson(route('manager.staff-accounts.status', $target), managerStaffStatus())->assertNotFound();
    expect($target->refresh()->account_status)->toBe('active');
});

test('audit failure rolls back Manager status changes and session token revocation', function () {
    $target = completedStaffTestUser('supervisor');
    $remember = $target->remember_token;
    DB::listen(static function ($query): void {
        if (str_starts_with($query->sql, 'insert into "iomdms"."audit_logs"')) {
            throw new RuntimeException('Audit storage unavailable.');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->put(route('manager.staff-accounts.status', $target), managerStaffStatus()))->toThrow(RuntimeException::class, 'Audit storage unavailable.');
    expect($target->refresh()->account_status)->toBe('active')->and($target->remember_token)->toBe($remember);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('Manager changes require confirmation, meaningful reason, valid state and no privileged fields', function (array $changes, string $field) {
    $target = completedStaffTestUser('supervisor');
    $this->putJson(route('manager.staff-accounts.status', $target), array_replace(managerStaffStatus(), $changes))->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($target->refresh()->account_status)->toBe('active');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with([
    [['confirmed' => false], 'confirmed'], [['reason' => '   '], 'reason'], [['reason' => 'short'], 'reason'],
    [['target_status' => 'inactive'], 'target_status'], [['expected_status' => 'deactivated'], 'target_status'],
    [['role' => 'admin'], 'role'], [['onboarding_status' => 'completed'], 'onboarding_status'], [['password' => 'ignored'], 'password'],
]);

test('Manager cannot invoke Admin creation, editing, setup or lifecycle endpoints', function () {
    $target = completedStaffTestUser('supervisor');
    $this->postJson(route('admin.accounts.store'), [])->assertForbidden();
    $this->putJson(route('admin.accounts.update', $target), [])->assertForbidden();
    $this->postJson(route('admin.accounts.setup-link', $target), [])->assertForbidden();
    $this->putJson(route('admin.accounts.status', $target), managerStaffStatus())->assertForbidden();
    $this->postJson(route('manager.staff-accounts.index'), [])->assertStatus(405);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('other roles cannot use any Manager staff endpoint', function (string $role) {
    $target = completedStaffTestUser('supervisor');
    $this->actingAs(completedStaffTestUser($role));
    $this->getJson(route('manager.staff-accounts.index'))->assertForbidden();
    $this->getJson(route('manager.staff-accounts.photo', $target))->assertForbidden();
    $this->getJson(route('manager.staff-accounts.responsibilities', $target))->assertForbidden();
    $this->putJson(route('manager.staff-accounts.status', $target), managerStaffStatus())->assertForbidden();
})->with(['admin', 'supervisor', 'outside_worker', 'delivery_staff']);

test('guest and incomplete Manager identities cannot retrieve staff with the required photo policy', function (string $fault, int $status) {
    config(['onboarding.profile_photo_required' => true]);
    match ($fault) {
        'guest' => auth()->logout(),
        'inactive' => $this->manager->forceFill(['account_status' => 'deactivated'])->save(),
        'photo' => Storage::disk('local')->delete(StaffOnboarding::photoPath($this->manager)),
        'password' => $this->manager->forceFill(['password_set_at' => null])->save(),
        'email' => $this->manager->forceFill(['email_verified_at' => null])->save(),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $this->manager->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
    };
    $this->getJson(route('manager.staff-accounts.index'))->assertStatus($status);
})->with([['guest', 401], ['inactive', 401], ['photo', 403], ['password', 403], ['email', 403], ['onboarding', 403]]);
