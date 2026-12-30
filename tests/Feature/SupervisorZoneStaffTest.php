<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Asia/Colombo'));
    $this->manager = completedStaffTestUser('manager');
    $this->supervisor = completedStaffTestUser('supervisor');
    $this->zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Zone Staff Test'], 'zone_id');
    $this->assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone,
        'effective_from' => '2026-12-19', 'effective_to' => '2026-12-21', 'status' => 'active',
    ], 'assignment_id');
    $this->actingAs($this->supervisor);
});

/** @param array<string, mixed> $attributes */
function zoneStaffTestTarget(string $role, string $zone, array $attributes = []): User
{
    $target = completedStaffTestUser($role, $attributes);
    DB::table('iomdms.'.($role === 'outside_worker' ? 'outside_workers' : 'delivery_staff'))
        ->where('user_id', $target->getKey())->update(['zone_id' => $zone]);

    return $target;
}

test('Supervisor lists only their zone staff and supports search and the two role filters', function () {
    $worker = zoneStaffTestTarget('outside_worker', $this->zone, ['name' => 'Worker %_Literal']);
    $driver = zoneStaffTestTarget('delivery_staff', $this->zone, ['name' => 'Driver Visible']);
    completedStaffTestUser('outside_worker');
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('supervisor/zone-staff')->where('accounts.total', 2)->has('roles', 2)->has('zones', 0)
        ->where('counts.statuses.all', 2)->where('counts.statuses.active', 2)->where('counts.statuses.verified', 2)
        ->where('counts.roles.outside_worker', 1)->where('counts.roles.delivery_staff', 1)->missing('counts.roles.admin'));
    foreach (['outside_worker' => $worker, 'delivery_staff' => $driver] as $role => $target) {
        $this->get(route('supervisor.zone-staff.index', ['role' => $role]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('accounts.total', 1)->where('accounts.data.0.user_id', $target->getKey()));
        $this->getJson(route('supervisor.zone-staff.show', $target))->assertOk()->assertJsonPath('user_id', $target->getKey())
            ->assertJsonMissingPath('password_hash')->assertJsonMissingPath('two_factor_secret');
        $this->get(route('supervisor.zone-staff.photo', $target))->assertOk();
    }
    $this->get(route('supervisor.zone-staff.index', ['search' => '%_']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accounts.total', 1)->where('accounts.data.0.user_id', $worker->getKey()));
    $this->get(route('supervisor.zone-staff.index', ['status' => 'deactivated']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accounts.total', 0)->where('counts.statuses.all', 2)->where('counts.statuses.deactivated', 0));
    foreach (['role' => 'manager', 'zone_id' => $this->zone, 'status' => 'unsupported'] as $key => $value) {
        $this->getJson(route('supervisor.zone-staff.index', [$key => $value]))->assertUnprocessable();
    }
});

test('hidden staff cannot be listed or accessed through details or photo URLs with the required photo policy', function (string $reason) {
    config(['onboarding.profile_photo_required' => true]);
    $target = zoneStaffTestTarget('outside_worker', $this->zone);
    match ($reason) {
        'zone' => DB::table('iomdms.outside_workers')->where('user_id', $target->getKey())->update([
            'zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Other zone'], 'zone_id'),
        ]),
        'inactive' => $target->forceFill(['account_status' => 'deactivated'])->save(),
        'email' => $target->forceFill(['email_verified_at' => null])->save(),
        'password' => $target->forceFill(['password_set_at' => null])->save(),
        'photo' => Storage::disk('local')->delete($target->profile_pic),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $target->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
        'location' => DB::table('iomdms.outside_workers')->where('user_id', $target->getKey())->update(['latitude' => null, 'longitude' => null]),
    };
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('accounts.total', 0));
    $this->getJson(route('supervisor.zone-staff.show', $target))->assertNotFound();
    $this->get(route('supervisor.zone-staff.photo', $target))->assertNotFound();
})->with(['zone', 'inactive', 'email', 'password', 'photo', 'onboarding', 'location']);

test('missing or noncurrent assignments grant no staff access', function (string $state) {
    $target = zoneStaffTestTarget('delivery_staff', $this->zone);
    $assignment = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment);
    match ($state) {
        'missing' => $assignment->delete(),
        'expired' => $assignment->update(['effective_from' => '2026-12-18', 'effective_to' => '2026-12-19']),
        'future' => $assignment->update(['effective_from' => '2026-12-21', 'effective_to' => '2026-12-22']),
        'ended' => $assignment->update(['status' => 'ended']),
        'cancelled' => $assignment->update(assignmentTestCancellation($this->manager->getKey(), '2026-12-19')),
        'scheduled' => (function () use ($assignment): void {
            $assignment->update(['status' => 'ended', 'effective_from' => '2026-12-18', 'effective_to' => '2026-12-19']);
            DB::table('iomdms.supervisor_zone_assignments')->insert([
                'manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone,
                'effective_from' => '2026-12-20', 'effective_to' => '2026-12-21', 'status' => 'scheduled', 'renewed_from_assignment_id' => $this->assignment,
            ]);
        })(),
    };
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accounts.total', 0)->where('emptyMessage', 'You do not currently have an assigned zone.'));
    $this->getJson(route('supervisor.zone-staff.show', $target))->assertNotFound();
    $this->get(route('supervisor.zone-staff.photo', $target))->assertNotFound();
})->with(['missing', 'expired', 'future', 'ended', 'cancelled', 'scheduled']);

test('Admin Manager and Supervisor details are never exposed as zone staff', function (string $role) {
    $target = completedStaffTestUser($role);
    $this->getJson(route('supervisor.zone-staff.show', $target))->assertNotFound();
    $this->get(route('supervisor.zone-staff.photo', $target))->assertNotFound();
})->with(['admin', 'manager', 'supervisor']);

test('a Driver in another zone cannot be listed or accessed by UUID', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('accounts.total', 0));
    $this->getJson(route('supervisor.zone-staff.show', $driver))->assertNotFound();
    $this->get(route('supervisor.zone-staff.photo', $driver))->assertNotFound();
});

test('zone staff has no mutation endpoints and cannot call other roles administration endpoints', function () {
    $target = zoneStaffTestTarget('delivery_staff', $this->zone);
    $this->postJson(route('supervisor.zone-staff.index'), [])->assertStatus(405);
    $this->putJson(route('supervisor.zone-staff.show', $target), ['account_status' => 'deactivated'])->assertStatus(405);
    $this->putJson(route('manager.staff-accounts.status', $target), ['target_status' => 'deactivated'])->assertForbidden();
    $this->putJson(route('admin.accounts.update', $target), ['name' => 'Forbidden'])->assertForbidden();
    expect($target->refresh()->account_status)->toBe('active');
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('non Supervisor roles cannot access zone staff or the legacy qualifications redirect', function (string $role) {
    $target = zoneStaffTestTarget('delivery_staff', $this->zone);
    $this->actingAs(completedStaffTestUser($role));
    $this->get(route('supervisor.zone-staff.index'))->assertForbidden();
    $this->getJson(route('supervisor.zone-staff.show', $target))->assertForbidden();
    $this->get(route('supervisor.zone-staff.photo', $target))->assertForbidden();
    $this->get(route('supervisor.qualifications-capacity.index'))->assertForbidden();
})->with(['admin', 'manager', 'delivery_staff', 'outside_worker']);

test('guest and unverified access remain restricted while the retired page redirects to zone staff', function () {
    $this->get(route('supervisor.qualifications-capacity.index'))->assertRedirect(route('supervisor.zone-staff.index'));
    $this->supervisor->forceFill(['email_verified_at' => null])->save();
    $this->get(route('supervisor.zone-staff.index'))->assertRedirect(route('verification.notice'));
    auth()->logout();
    $this->get(route('supervisor.zone-staff.index'))->assertRedirect(route('login'));
});
