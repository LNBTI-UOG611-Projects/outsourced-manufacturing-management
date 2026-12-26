<?php

use App\Manufacturing\StockAllocationValidator;
use App\Models\NetType;
use App\Models\Stock;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Asia/Colombo'));
    $this->manager = completedStaffTestUser('manager');
    $this->supervisor = completedStaffTestUser('supervisor');
    $this->worker = completedStaffTestUser('outside_worker', ['name' => 'Qualified Worker %_']);
    $this->zone = DB::table('iomdms.outside_workers')->where('user_id', $this->worker->getKey())->value('zone_id');
    $this->assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'supervisor_id' => $this->supervisor->getKey(), 'manager_id' => $this->manager->getKey(), 'zone_id' => $this->zone,
        'effective_from' => '2026-12-19', 'effective_to' => '2026-12-21', 'status' => 'active',
    ], 'assignment_id');
    $this->net = NetType::query()->create(['type_name' => 'Active Net', 'unit_mfg_price' => '10.00']);
    $this->actingAs($this->supervisor);
});

function qualificationTestSkill(string $worker, string $net, int $capacity = 10): string
{
    return DB::table('iomdms.worker_qualifications')->insertGetId(['outside_worker_id' => $worker, 'net_type_id' => $net, 'weekly_capacity' => $capacity], 'qualification_id');
}

function qualificationTestPayload(string $worker, array $changes = []): array
{
    return ['confirmed' => true, 'qualifications' => DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $worker)->orderBy('qualification_id')->get()
        ->map(fn ($row): array => array_replace([
            'qualification_id' => $row->qualification_id, 'weekly_capacity' => $row->weekly_capacity, 'status' => $row->status,
            'expected_weekly_capacity' => $row->weekly_capacity, 'expected_status' => $row->status,
        ], $changes[$row->qualification_id] ?? []))->all()];
}

test('zone staff loads qualifications only when an authorized Worker profile is opened', function () {
    $skill = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $inactive = NetType::query()->create(['type_name' => 'Inactive Net', 'unit_mfg_price' => '5.00']);
    $inactive->forceFill(['status' => 'inactive'])->save();
    qualificationTestSkill($this->worker->getKey(), $inactive->getKey(), 8);
    completedStaffTestUser('outside_worker');
    $driver = completedStaffTestUser('delivery_staff');
    DB::table('iomdms.delivery_staff')->where('user_id', $driver->getKey())->update(['zone_id' => $this->zone]);
    $this->get(route('supervisor.zone-staff.index', ['search' => '%_']))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('supervisor/zone-staff')->where('accounts.total', 1)
        ->where('accounts.data.0.user_id', $this->worker->getKey())->missing('accounts.data.0.qualifications')->missing('netTypes'));
    $this->getJson(route('supervisor.zone-staff.qualifications', $this->worker))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('worker_id', $this->worker->getKey())
        ->assertJsonCount(2, 'qualifications')->assertJsonCount(1, 'netTypes')
        ->assertJsonPath('netTypes.0.net_type_id', $this->net->getKey());
    $this->getJson(route('supervisor.zone-staff.qualifications', $driver))->assertNotFound();
    $this->get(route('supervisor.qualifications-capacity.index'))->assertRedirect(route('supervisor.zone-staff.index'));
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $skill]);
});

test('Supervisor can add bulk edit and disqualify without deleting records or capacity', function () {
    $this->post(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertRedirect()->assertSessionHasNoErrors();
    $id = DB::table('iomdms.worker_qualifications')->sole()->qualification_id;
    $url = route('supervisor.qualifications-capacity.update', $this->worker);
    $this->patch($url, qualificationTestPayload($this->worker->getKey(), [$id => ['weekly_capacity' => 12]]))->assertRedirect()->assertSessionHasNoErrors();
    $this->patch($url, qualificationTestPayload($this->worker->getKey(), [$id => ['status' => 'disqualified']]))->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id, 'weekly_capacity' => 12, 'status' => 'disqualified']);
    $this->assertDatabaseCount('iomdms.worker_qualifications', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 3);
    $this->assertDatabaseHas('iomdms.audit_logs', ['actor_user_id' => $this->supervisor->getKey(), 'entity_id' => $id, 'action' => 'worker_qualification.updated']);
    $this->deleteJson('/supervisor/qualifications-capacity/'.$this->worker->getKey().'/qualifications/'.$id)->assertNotFound();
    $this->assertDatabaseCount('iomdms.worker_qualifications', 1);
});

test('duplicate inactive and nonexistent net types are rejected without extra audits', function () {
    qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $url = route('supervisor.qualifications-capacity.store', $this->worker);
    $this->postJson($url, ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertUnprocessable()->assertJsonValidationErrors('net_type_id');
    $this->net->forceFill(['status' => 'inactive'])->save();
    $this->postJson($url, ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertUnprocessable()->assertJsonValidationErrors('net_type_id');
    $this->postJson($url, ['net_type_id' => (string) Str::uuid(), 'weekly_capacity' => 10])->assertUnprocessable()->assertJsonValidationErrors('net_type_id');
    $this->assertDatabaseCount('iomdms.worker_qualifications', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('qualifications cannot be deleted and other Worker records and NET types remain unchanged', function () {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $otherWorker = completedStaffTestUser('outside_worker');
    $otherId = qualificationTestSkill($otherWorker->getKey(), $this->net->getKey());
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.$id,
        ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id, 'status' => 'qualified']);
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $otherId]);
    $this->assertDatabaseHas('iomdms.net_types', ['net_type_id' => $this->net->getKey()]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('even confirmed or stale delete payloads cannot remove qualifications', function (array $changes) {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.$id,
        array_replace(['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'], $changes))
        ->assertNotFound();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id, 'weekly_capacity' => 10, 'status' => 'qualified']);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with([[['confirmed' => false]], [['expected_weekly_capacity' => 9]], [['expected_status' => 'disqualified']]]);

test('there is no delete endpoint for this or another zone', function () {
    $other = completedStaffTestUser('outside_worker');
    $id = qualificationTestSkill($other->getKey(), $this->net->getKey());
    foreach ([$this->worker, $other] as $target) {
        $this->deleteJson('/supervisor/zone-staff/'.$target->getKey().'/qualifications/'.$id,
            ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    }
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('qualification deletion remains unavailable with a future stock plan', function () {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $stock = new Stock(['outside_worker_id' => $this->worker->getKey(), 'week_start_date' => '2026-12-21', 'planned_quantity' => 2]);
    $stock->forceFill(['net_type_id' => $this->net->getKey(), 'status' => StockStatus::Planned])->save();
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.$id,
        ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id]);
    $this->assertDatabaseHas('iomdms.stocks', ['stock_id' => $stock->getKey()]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('weekly capacity must be a positive whole database integer', function (mixed $capacity) {
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => $capacity])
        ->assertUnprocessable()->assertJsonValidationErrors('weekly_capacity');
    $this->assertDatabaseCount('iomdms.worker_qualifications', 0);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with([0, -1, 1.5, 'invalid', 2147483648, true]);

test('unverified inactive or out of zone Workers cannot be listed or mutated with the required photo policy', function (string $reason) {
    config(['onboarding.profile_photo_required' => true]);
    match ($reason) {
        'zone' => DB::table('iomdms.outside_workers')->where('user_id', $this->worker->getKey())->update(['zone_id' => DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Other zone', 'delivery_day' => 1], 'zone_id')]),
        'inactive' => $this->worker->forceFill(['account_status' => 'deactivated'])->save(),
        'email' => $this->worker->forceFill(['email_verified_at' => null])->save(),
        'password' => $this->worker->forceFill(['password_set_at' => null])->save(),
        'photo' => Storage::disk('local')->delete($this->worker->profile_pic),
        'location' => DB::table('iomdms.outside_workers')->where('user_id', $this->worker->getKey())->update(['latitude' => null, 'longitude' => null]),
        'onboarding' => DB::table('iomdms.company_staff')->where('user_id', $this->worker->getKey())->update(['onboarding_status' => 'pending', 'onboarding_completed_at' => null]),
    };
    $skill = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $params = $this->worker;
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('accounts.total', 0));
    $this->getJson(route('supervisor.zone-staff.qualifications', $this->worker))->assertNotFound();
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 20])->assertNotFound();
    $this->patchJson(route('supervisor.qualifications-capacity.update', $params), qualificationTestPayload($this->worker->getKey(), [$skill => ['weekly_capacity' => 12]]))->assertNotFound();
    $this->deleteJson(route('supervisor.qualifications-capacity.update', $params))->assertStatus(405);
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $skill, 'weekly_capacity' => 10]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
})->with(['zone', 'inactive', 'email', 'password', 'photo', 'location', 'onboarding']);

test('missing expired future or cancelled zone assignments permit no writes', function (string $state) {
    $query = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $this->assignment);
    match ($state) {
        'missing' => $query->delete(),
        'expired' => $query->update(['effective_from' => '2026-12-18', 'effective_to' => '2026-12-19']),
        'future' => $query->update(['effective_from' => '2026-12-21', 'effective_to' => '2026-12-22']),
        'cancelled' => $query->update(assignmentTestCancellation($this->manager->getKey(), '2026-12-19')),
    };
    $this->get(route('supervisor.zone-staff.index'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('accounts.total', 0)
        ->where('emptyMessage', 'You do not currently have an assigned zone.'));
    $this->getJson(route('supervisor.zone-staff.qualifications', $this->worker))->assertNotFound();
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertForbidden();
    $this->assertDatabaseCount('iomdms.worker_qualifications', 0);
})->with(['missing', 'expired', 'future', 'cancelled']);

test('other roles cannot read or manage Supervisor qualifications', function (string $role) {
    $this->actingAs(completedStaffTestUser($role));
    $this->get(route('supervisor.qualifications-capacity.index'))->assertForbidden();
    $this->getJson(route('supervisor.zone-staff.qualifications', $this->worker))->assertForbidden();
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertForbidden();
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.(string) Str::uuid(),
        ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    $this->assertDatabaseCount('iomdms.worker_qualifications', 0);
})->with(['admin', 'manager', 'delivery_staff', 'outside_worker']);

test('revoked sessions cannot mutate qualifications after reactivation', function () {
    DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $this->manager->getKey(), 'entity_type' => 'system_users', 'entity_id' => $this->supervisor->getKey(), 'action' => 'account.deactivated']);
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertUnauthorized();
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.(string) Str::uuid(),
        ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    $this->assertDatabaseCount('iomdms.worker_qualifications', 0);
});

test('confirmation and current capacity and status prevent stale or accidental bulk edits', function () {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $url = route('supervisor.qualifications-capacity.update', $this->worker);
    $payload = qualificationTestPayload($this->worker->getKey());
    unset($payload['confirmed']);
    $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    $this->patchJson($url, qualificationTestPayload($this->worker->getKey(), [$id => ['expected_weekly_capacity' => 9]]))->assertUnprocessable()->assertJsonValidationErrors('qualifications');
    $this->patchJson($url, qualificationTestPayload($this->worker->getKey(), [$id => ['expected_status' => 'disqualified']]))->assertUnprocessable()->assertJsonValidationErrors('qualifications');
    $this->patch($url, qualificationTestPayload($this->worker->getKey()))->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('disqualification preserves completed production and excludes only future allocations', function () {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $stock = new Stock(['outside_worker_id' => $this->worker->getKey(), 'week_start_date' => '2026-12-14', 'planned_quantity' => 3]);
    $stock->status = StockStatus::Completed;
    $stock->save();
    for ($i = 1; $i <= 3; $i++) {
        DB::table('iomdms.stock_items')->insert(['stock_id' => $stock->getKey(), 'net_type_id' => $this->net->getKey(), 'unique_net_no' => 'QUAL-TEST-'.$i, 'applied_unit_price' => '10.00', 'status' => 'completed', 'progress_percent' => 100, 'completed_at' => now()]);
    }
    $history = DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson();
    $this->deleteJson('/supervisor/zone-staff/'.$this->worker->getKey().'/qualifications/'.$id,
        ['confirmed' => true, 'expected_weekly_capacity' => 10, 'expected_status' => 'qualified'])->assertNotFound();
    $url = route('supervisor.qualifications-capacity.update', $this->worker);
    $this->patchJson($url, qualificationTestPayload($this->worker->getKey(), [$id => ['weekly_capacity' => 2]]))->assertUnprocessable()->assertJsonValidationErrors('qualifications.0.weekly_capacity');
    $this->patch($url, qualificationTestPayload($this->worker->getKey(), [$id => ['status' => 'disqualified']]))->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id, 'weekly_capacity' => 10, 'status' => 'disqualified']);
    $validator = app(StockAllocationValidator::class);
    $limits = $validator->limits($this->worker->getKey(), '2026-12-21');
    expect($validator->errors($limits, [$this->net->getKey() => 1]))->toHaveKey('qualification.'.$this->net->getKey());
    expect(DB::table('iomdms.stock_items')->orderBy('item_id')->get()->toJson())->toBe($history);
    expect($stock->fresh()->status)->toBe(StockStatus::Completed);
    $this->patch($url, qualificationTestPayload($this->worker->getKey(), [$id => ['status' => 'qualified']]))->assertRedirect()->assertSessionHasNoErrors();
    expect($validator->errors($validator->limits($this->worker->getKey(), '2026-12-21'), [$this->net->getKey() => 1]))->toBe([]);
    $this->assertDatabaseCount('iomdms.worker_qualifications', 1);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
});

test('qualification IDs cannot be moved between Workers and non Workers cannot receive qualifications', function () {
    $other = completedStaffTestUser('outside_worker');
    DB::table('iomdms.outside_workers')->where('user_id', $other->getKey())->update(['zone_id' => $this->zone]);
    $skill = qualificationTestSkill($other->getKey(), $this->net->getKey());
    $this->patchJson(route('supervisor.qualifications-capacity.update', $this->worker), qualificationTestPayload($other->getKey()))->assertUnprocessable()->assertJsonValidationErrors('qualifications');
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->manager), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertNotFound();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $skill, 'outside_worker_id' => $other->getKey(), 'weekly_capacity' => 10]);
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
});

test('guest and unverified Supervisor qualification requests remain restricted', function () {
    $this->supervisor->forceFill(['email_verified_at' => null])->save();
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertForbidden();
    auth()->logout();
    $this->get(route('supervisor.qualifications-capacity.index'))->assertRedirect(route('login'));
    $this->postJson(route('supervisor.qualifications-capacity.store', $this->worker), ['net_type_id' => $this->net->getKey(), 'weekly_capacity' => 10])->assertUnauthorized();
    $this->assertDatabaseCount('iomdms.worker_qualifications', 0);
});

test('bulk edits are atomic and require the complete current set of qualifications', function () {
    $first = qualificationTestSkill($this->worker->getKey(), $this->net->getKey());
    $secondNet = NetType::query()->create(['type_name' => 'Second Net', 'unit_mfg_price' => '20.00']);
    $second = qualificationTestSkill($this->worker->getKey(), $secondNet->getKey(), 20);
    $url = route('supervisor.qualifications-capacity.update', $this->worker);
    $this->patchJson($url, qualificationTestPayload($this->worker->getKey(), [$first => ['status' => 'disqualified'], $second => ['weekly_capacity' => 0]]))->assertUnprocessable();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $first, 'status' => 'qualified']);
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $second, 'weekly_capacity' => 20]);
    $partial = qualificationTestPayload($this->worker->getKey());
    array_pop($partial['qualifications']);
    $this->patchJson($url, $partial)->assertUnprocessable()->assertJsonValidationErrors('qualifications');
    $duplicate = qualificationTestPayload($this->worker->getKey());
    $duplicate['qualifications'][1] = $duplicate['qualifications'][0];
    $this->patchJson($url, $duplicate)->assertUnprocessable();
    $this->patchJson($url, qualificationTestPayload($this->worker->getKey(), [$first => ['status' => 'invalid']]))->assertUnprocessable();
    $this->assertDatabaseCount('iomdms.audit_logs', 0);
    $this->patch($url, qualificationTestPayload($this->worker->getKey(), [$first => ['status' => 'disqualified'], $second => ['weekly_capacity' => 25]]))->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $first, 'status' => 'disqualified', 'weekly_capacity' => 10]);
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $second, 'weekly_capacity' => 25]);
    $this->assertDatabaseCount('iomdms.audit_logs', 2);
});

test('the versioned status migration preserves qualification identifiers and capacities', function () {
    $id = qualificationTestSkill($this->worker->getKey(), $this->net->getKey(), 17);
    DB::statement('ALTER TABLE iomdms.worker_qualifications DROP CONSTRAINT ck_worker_qualifications_status, DROP COLUMN status');
    $migration = require database_path('migrations/2026_12_20_080000_add_status_to_worker_qualifications_table.php');
    $migration->up();
    $this->assertDatabaseHas('iomdms.worker_qualifications', ['qualification_id' => $id, 'outside_worker_id' => $this->worker->getKey(), 'net_type_id' => $this->net->getKey(), 'weekly_capacity' => 17, 'status' => 'qualified']);
});
