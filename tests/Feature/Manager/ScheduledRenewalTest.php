<?php

use App\Accounts\AccountResponsibilities;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Zones\AssignmentPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 12:00', Stock::BUSINESS_TIMEZONE));
    $this->manager = completedStaffTestUser('manager');
    $this->supervisor = completedStaffTestUser('supervisor');
    $this->zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Renewal zone', 'delivery_day' => 1], 'zone_id');
    $this->parent = DB::table('iomdms.supervisor_zone_assignments')->insertGetId(['manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone, 'effective_from' => '2026-12-19', 'effective_to' => '2026-12-20', 'status' => 'active'], 'assignment_id');
    $this->actingAs($this->manager);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function scheduledRenewalPayload(string $id): array
{
    return ['expected_version' => DB::scalar('SELECT xmin::text FROM iomdms.supervisor_zone_assignments WHERE assignment_id = ?', [$id]), 'confirmed' => true, 'effective_to' => '2026-12-27'];
}

test('scheduled renewal transitions on read across inclusive date boundaries without a job', function (string $date, string $parentStatus, string $childStatus, bool $childEffective) {
    $this->post(route('manager.zones.renew', [$this->zone, $this->parent]), scheduledRenewalPayload($this->parent))->assertSessionHasNoErrors();
    $child = DB::table('iomdms.supervisor_zone_assignments')->where('renewed_from_assignment_id', $this->parent)->sole();
    expect($child->status)->toBe('scheduled');
    CarbonImmutable::setTestNow(CarbonImmutable::parse($date, Stock::BUSINESS_TIMEZONE));
    $history = collect($this->getJson(route('manager.zones.show', $this->zone))->assertOk()->json('assignments'));
    expect($history->firstWhere('assignment_id', $this->parent)['status'])->toBe($parentStatus)
        ->and($history->firstWhere('assignment_id', $child->assignment_id)['status'])->toBe($childStatus)
        ->and($history->firstWhere('assignment_id', $child->assignment_id)['effective'])->toBe($childEffective);
    expect(AssignmentPeriod::query(AssignmentPeriod::today(), AssignmentPeriod::today())->where('assignment_id', $child->assignment_id)->exists())->toBe($childEffective);
    $this->assertDatabaseHas('iomdms.supervisor_zone_assignments', ['assignment_id' => $this->parent, 'status' => 'active', 'effective_to' => '2026-12-20']);
    $this->assertDatabaseHas('iomdms.supervisor_zone_assignments', ['assignment_id' => $child->assignment_id, 'status' => 'scheduled', 'effective_from' => '2026-12-21']);
})->with([
    ['2026-12-20 23:59:59', 'active', 'scheduled', false],
    ['2026-12-21 00:00:00', 'ended', 'active', true],
    ['2026-12-27 23:59:59', 'ended', 'active', true],
    ['2026-12-28 00:00:00', 'ended', 'ended', false],
]);

test('scheduled renewals grant effective manufacturing and route access only when their dates begin', function () {
    $this->post(route('manager.zones.renew', [$this->zone, $this->parent]), scheduledRenewalPayload($this->parent))->assertSessionHasNoErrors();
    $version = DB::scalar('SELECT xmin::text FROM iomdms.supervisor_zone_assignments WHERE assignment_id = ?', [$this->parent]);
    $this->post(route('manager.zones.cancel', [$this->zone, $this->parent]), ['expected_version' => $version, 'confirmed' => true, 'reason' => 'Cancel current responsibility; retain approved renewal.'])->assertSessionHasNoErrors();
    $workforce = app(WeeklyStockWorkforce::class);
    expect($workforce->currentZone($this->supervisor->getKey(), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'])->toBeNull();
    expect(app(AccountResponsibilities::class)->blockingWarnings($this->supervisor))->not->toBe([]);
    $this->actingAs($this->supervisor)->get(route('supervisor.routes.index'))->assertInertia(fn (Assert $page) => $page->has('zones', 0));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 00:00', Stock::BUSINESS_TIMEZONE));
    expect($workforce->currentZone($this->supervisor->getKey(), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'])->toBe($this->zone);
    expect($workforce->coversWeek($this->supervisor->getKey(), $this->zone, CarbonImmutable::today(Stock::BUSINESS_TIMEZONE), CarbonImmutable::today(Stock::BUSINESS_TIMEZONE)))->toBeTrue();
    $this->get(route('supervisor.routes.index'))->assertInertia(fn (Assert $page) => $page->where('zones.0.zone_id', $this->zone));
    $this->actingAs($this->manager)->get(route('manager.staff-accounts.index', ['zone_id' => $this->zone]))->assertInertia(fn (Assert $page) => $page->where('accounts.total', 1)->where('accounts.data.0.user_id', $this->supervisor->getKey()));
});

test('ordinary future and backdated requests cannot create scheduled assignments', function (string $date) {
    $otherZone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Other renewal zone', 'delivery_day' => 2], 'zone_id');
    $otherSupervisor = completedStaffTestUser('supervisor');
    $body = ['supervisor_id' => $otherSupervisor->getKey(), 'effective_from' => $date, 'effective_to' => '2026-12-27', 'confirmed' => true];
    $this->postJson(route('manager.zones.assign', $otherZone), $body)->assertUnprocessable()->assertJsonValidationErrors('effective_from');
    $this->postJson(route('manager.zones.assign', $otherZone), [...$body, 'status' => 'scheduled'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 1);
})->with(['2026-12-19', '2026-12-21']);

test('PostgreSQL permits scheduled linked renewals but rejects scheduled ordinary assignments', function () {
    $row = ['manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone, 'effective_from' => '2026-12-21', 'effective_to' => '2026-12-27', 'status' => 'scheduled'];
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert($row)))->toThrow(QueryException::class, 'ck_supervisor_zone_assignments_scheduled_renewal');
    DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, 'renewed_from_assignment_id' => $this->parent]);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 2);
});

test('status migration preserves existing renewal dates metadata audit history and overlap constraints', function () {
    DB::unprepared("ALTER TABLE iomdms.supervisor_zone_assignments DROP CONSTRAINT ck_supervisor_zone_assignments_scheduled_renewal, DROP CONSTRAINT ck_supervisor_zone_assignments_status, ADD CONSTRAINT ck_supervisor_zone_assignments_status CHECK (status IN ('active','ended','cancelled'))");
    DB::table('iomdms.supervisor_zone_assignments')->insert(['manager_id' => $this->manager->getKey(), 'supervisor_id' => $this->supervisor->getKey(), 'zone_id' => $this->zone, 'effective_from' => '2026-12-21', 'effective_to' => '2026-12-27', 'status' => 'active', 'renewed_from_assignment_id' => $this->parent, 'description' => 'Previously approved renewal.']);
    $before = DB::table('iomdms.supervisor_zone_assignments')->orderBy('assignment_id')->get()->all();
    $audit = DB::table('iomdms.audit_logs')->get()->all();
    (require database_path('migrations/2026_12_20_070000_restore_scheduled_supervisor_renewals.php'))->up();
    expect(DB::table('iomdms.supervisor_zone_assignments')->orderBy('assignment_id')->get()->all())->toEqual($before)
        ->and(DB::table('iomdms.audit_logs')->get()->all())->toEqual($audit)
        ->and((int) DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid='iomdms.supervisor_zone_assignments'::regclass AND contype='x' AND convalidated"))->toBe(2);
});
