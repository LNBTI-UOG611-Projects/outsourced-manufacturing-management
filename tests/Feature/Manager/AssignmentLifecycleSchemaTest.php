<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

function assignmentSchemaFixture(): array
{
    $manager = completedStaffTestUser('manager');
    $supervisor = completedStaffTestUser('supervisor');
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Lifecycle schema zone', 'delivery_day' => 1], 'zone_id');

    return ['manager_id' => $manager->getKey(), 'supervisor_id' => $supervisor->getKey(), 'zone_id' => $zone,
        'effective_from' => '2026-12-19', 'effective_to' => '2026-12-31', 'status' => 'active'];
}

function legacyAssignmentSchema(): void
{
    DB::unprepared("ALTER TABLE iomdms.supervisor_zone_assignments
        DROP COLUMN occupancy_period CASCADE,
        DROP COLUMN renewed_from_assignment_id CASCADE,
        DROP COLUMN description,
        DROP COLUMN cancelled_at CASCADE,
        DROP COLUMN cancelled_by CASCADE,
        DROP COLUMN cancellation_reason,
        ALTER COLUMN effective_to DROP NOT NULL,
        DROP CONSTRAINT ck_supervisor_zone_assignments_status,
        ADD CONSTRAINT ck_supervisor_zone_assignments_status CHECK (status IN ('active','scheduled','ended','cancelled'));
        DROP INDEX IF EXISTS iomdms.ix_supervisor_zone_assignments_manager;
        DROP INDEX IF EXISTS iomdms.ix_supervisor_zone_assignments_cancelled_by;
        DROP INDEX IF EXISTS iomdms.ix_supervisor_zone_assignments_zone_dates;
        DROP INDEX IF EXISTS iomdms.ix_supervisor_zone_assignments_supervisor_dates;");
}

test('fresh initialization installs mandatory dates metadata foreign keys and database overlap protection', function () {
    expect(Schema::hasColumns('iomdms.supervisor_zone_assignments', ['description', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'renewed_from_assignment_id', 'occupancy_period']))->toBeTrue();
    expect(DB::scalar("SELECT is_nullable FROM information_schema.columns WHERE table_schema='iomdms' AND table_name='supervisor_zone_assignments' AND column_name='effective_to'"))->toBe('NO');
    expect(DB::table('public.migrations')->where('migration', '2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle')->exists())->toBeTrue();
    expect(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid='iomdms.supervisor_zone_assignments'::regclass AND contype='x' AND convalidated"))->toBe(2);
    expect(DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid='iomdms.supervisor_zone_assignments'::regclass AND contype='f' AND convalidated"))->toBe(5);
});

test('PostgreSQL rejects overlap independently of application validation in both directions', function (bool $sameZone) {
    $row = assignmentSchemaFixture();
    DB::table('iomdms.supervisor_zone_assignments')->insert($row);
    $other = assignmentSchemaFixture();
    $candidate = $sameZone ? [...$other, 'zone_id' => $row['zone_id']] : [...$other, 'supervisor_id' => $row['supervisor_id']];
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert($candidate)))->toThrow(QueryException::class, $sameZone ? 'ex_supervisor_zone_assignments_zone' : 'ex_supervisor_zone_assignments_supervisor');
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 1);
})->with([true, false]);

test('database ranges include the final day and allow the immediately following day', function () {
    $row = assignmentSchemaFixture();
    DB::table('iomdms.supervisor_zone_assignments')->insert($row);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, 'effective_from' => '2026-12-31', 'effective_to' => '2027-01-07'])))->toThrow(QueryException::class);
    DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, 'effective_from' => '2027-01-01', 'effective_to' => '2027-01-07']);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 2);
});

test('cancellation keeps historical occupancy but releases the cancellation date without changing planned dates', function () {
    $row = [...assignmentSchemaFixture(), 'effective_from' => '2026-12-01'];
    $cancel = assignmentTestCancellation($row['manager_id'], '2026-12-19');
    DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, ...$cancel]);
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, 'effective_from' => '2026-12-18', 'effective_to' => '2026-12-18'])))->toThrow(QueryException::class);
    DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, 'effective_from' => '2026-12-19']);
    $this->assertDatabaseHas('iomdms.supervisor_zone_assignments', ['status' => 'cancelled', 'effective_to' => '2026-12-31']);
});

test('database rejects missing end dates invalid states dates and incomplete cancellation metadata', function (array $changes) {
    $row = assignmentSchemaFixture();
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert([...$row, ...$changes])))->toThrow(QueryException::class);
})->with([[['effective_to' => null]], [['status' => 'scheduled']], [['effective_to' => '2026-12-18']], [['status' => 'cancelled']]]);

test('renewal parent references and unique continuation protection are database enforced', function () {
    $row = assignmentSchemaFixture();
    $id = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([...$row, 'effective_to' => '2026-12-19'], 'assignment_id');
    $child = [...$row, 'effective_from' => '2026-12-20', 'renewed_from_assignment_id' => $id];
    DB::table('iomdms.supervisor_zone_assignments')->insert($child);
    $other = assignmentSchemaFixture();
    expect(fn () => DB::transaction(fn () => DB::table('iomdms.supervisor_zone_assignments')->insert([...$other, 'renewed_from_assignment_id' => $id])))->toThrow(QueryException::class, 'uq_supervisor_zone_assignments_renewal');
});

test('upgrade preserves finite legacy assignments and all original relationships', function () {
    legacyAssignmentSchema();
    $row = assignmentSchemaFixture();
    $id = DB::table('iomdms.supervisor_zone_assignments')->insertGetId($row, 'assignment_id');
    $before = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->first();
    (require database_path('migrations/2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php'))->up();
    $after = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->first();
    foreach ((array) $before as $key => $value) {
        expect($after->$key)->toBe($value);
    }
    expect($after->cancelled_at)->toBeNull()->and($after->renewed_from_assignment_id)->toBeNull();
});

test('upgrade stops for legacy data needing explicit decisions without inventing history', function (array $changes) {
    legacyAssignmentSchema();
    $row = [...assignmentSchemaFixture(), ...$changes];
    $id = DB::table('iomdms.supervisor_zone_assignments')->insertGetId($row, 'assignment_id');
    $before = DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->first();
    expect(fn () => (require database_path('migrations/2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php'))->up())->toThrow(RuntimeException::class, $id);
    expect(DB::table('iomdms.supervisor_zone_assignments')->where('assignment_id', $id)->first())->toEqual($before);
    expect(Schema::hasColumn('iomdms.supervisor_zone_assignments', 'description'))->toBeFalse();
})->with([[['effective_to' => null]], [['status' => 'scheduled']], [['status' => 'cancelled']]]);

test('upgrade reports conflicting legacy IDs without deleting or merging them', function () {
    legacyAssignmentSchema();
    $row = assignmentSchemaFixture();
    DB::table('iomdms.supervisor_zone_assignments')->insert([$row, $row]);
    expect(fn () => (require database_path('migrations/2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php'))->up())->toThrow(RuntimeException::class, 'overlapping legacy assignments');
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 2);
});

test('unmigrated Zone Management reports unavailable and blocks writes without changing records', function () {
    $row = assignmentSchemaFixture();
    legacyAssignmentSchema();
    $this->actingAs(User::findOrFail($row['manager_id']))->get(route('manager.zones.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('migrationRequired', true));
    $this->postJson(route('manager.zones.assign', $row['zone_id']), [])->assertStatus(503);
    $this->assertDatabaseCount('iomdms.supervisor_zone_assignments', 0);
});
