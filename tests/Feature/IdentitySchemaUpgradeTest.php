<?php

use App\Actions\IomdmsDatabase;
use App\Actions\WriteStaffProfile;
use App\UserRole;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;

test('database initialization refuses preserved database names before connecting', function (string $database) {
    $this->artisan('iomdms:database', ['--database' => $database])->assertFailed();
})->with(['iomdms', 'iomdms_test', 'iomdms_vismal_demo', 'postgres', 'template1']);

test('initialization refuses a populated integration database without changing its records', function () {
    $mock = Mockery::mock(PostgresConnection::class);
    $mock->expects('getDatabaseName')->twice()->andReturn('iomdms_tempmain_guard');
    $mock->expects('getDriverName')->andReturn('pgsql');
    $mock->expects('scalar')->with('SELECT current_database()')->andReturn('iomdms_tempmain_guard');
    $mock->expects('scalar')->with("SELECT count(*) FROM information_schema.tables WHERE table_schema NOT IN ('pg_catalog', 'information_schema') AND table_type = 'BASE TABLE'")->andReturn(35);
    $mock->shouldNotReceive('unprepared');
    expect(fn () => IomdmsDatabase::initialize($mock))->toThrow(RuntimeException::class, 'empty database');
});

test('legacy identity upgrades require explicit mappings and preserve identities and employee codes', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $id = $driver->getKey();
    $hash = $driver->password_hash;
    $zone = DB::table('iomdms.delivery_staff')->where('user_id', $id)->value('zone_id');
    DB::table('iomdms.company_staff')->where('user_id', $id)->update(['employee_code' => 'DS000042']);
    DB::statement("ALTER TABLE iomdms.company_staff DROP COLUMN onboarding_status, DROP COLUMN onboarding_completed_at, ADD COLUMN status VARCHAR(40) NOT NULL DEFAULT 'active'");
    DB::statement('ALTER TABLE iomdms.system_users DROP COLUMN password_set_at');
    DB::statement('ALTER TABLE iomdms.delivery_staff DROP COLUMN zone_id');
    $migration = require database_path('migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'backfill plan');
    expect(Schema::hasColumn('iomdms.company_staff', 'status'))->toBeTrue()
        ->and(Schema::hasColumn('iomdms.system_users', 'password_set_at'))->toBeFalse();
    config(['iomdms.identity_backfill' => [
        'acknowledge_legacy_staff_status_removal' => true,
        'users' => [$id => ['password_set_at' => now()->toIso8601String(), 'account_status' => 'active']],
        'staff' => [$id => ['onboarding_status' => 'completed', 'onboarding_completed_at' => now()->toIso8601String()]],
        'drivers' => [$id => ['zone_id' => $zone]],
    ]]);
    $plan = config('iomdms.identity_backfill');
    config(['iomdms.identity_backfill.users.'.$id.'.password_hash' => 'forbidden']);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'unsupported fields');
    expect(Schema::hasColumn('iomdms.system_users', 'password_set_at'))->toBeFalse();
    config(['iomdms.identity_backfill' => $plan]);
    $migration->up();
    $this->assertDatabaseHas('iomdms.system_users', ['user_id' => $id, 'password_hash' => $hash]);
    $this->assertDatabaseHas('iomdms.company_staff', ['user_id' => $id, 'employee_code' => 'DS000042', 'onboarding_status' => 'completed']);
    $this->assertDatabaseHas('iomdms.delivery_staff', ['user_id' => $id, 'zone_id' => $zone]);
    expect(WriteStaffProfile::employeeCodePreview(UserRole::Driver))->toBe('DS000043');
    expect(Schema::hasColumn('iomdms.company_staff', 'status'))->toBeFalse()
        ->and(DB::scalar('SELECT nextval(\'iomdms.driver_employee_code_seq\')'))->toBe(43);
});

test('an already overlaid identity schema can be adopted without resetting employee sequences', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $sequence = 'iomdms.driver_employee_code_seq';
    DB::statement('ALTER SEQUENCE '.$sequence.' RESTART WITH 500');
    $migration = require database_path('migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php');
    $migration->up();
    $migration->up();
    expect(WriteStaffProfile::employeeCodePreview(UserRole::Driver))->toBe('DS000500');
    expect(DB::scalar('SELECT nextval(\'iomdms.driver_employee_code_seq\')'))->toBe(500);
    $this->assertDatabaseHas('iomdms.delivery_staff', ['user_id' => $driver->getKey()]);
});

test('reviewed legacy deactivation revokes remembered credentials and reset tokens atomically', function () {
    $driver = completedStaffTestUser('delivery_staff');
    $id = $driver->getKey();
    $remember = $driver->remember_token;
    $token = Password::broker()->createToken($driver);
    $zone = DB::table('iomdms.delivery_staff')->where('user_id', $id)->value('zone_id');
    DB::statement("ALTER TABLE iomdms.company_staff DROP COLUMN onboarding_status, DROP COLUMN onboarding_completed_at, ADD COLUMN status VARCHAR(40) NOT NULL DEFAULT 'inactive'");
    DB::statement('ALTER TABLE iomdms.system_users DROP COLUMN password_set_at');
    DB::statement('ALTER TABLE iomdms.delivery_staff DROP COLUMN zone_id');
    config(['iomdms.identity_backfill' => [
        'acknowledge_legacy_staff_status_removal' => true,
        'users' => [$id => ['password_set_at' => now()->toIso8601String(), 'account_status' => 'deactivated']],
        'staff' => [$id => ['onboarding_status' => 'completed', 'onboarding_completed_at' => now()->toIso8601String()]],
        'drivers' => [$id => ['zone_id' => $zone]],
    ]]);
    $migration = require database_path('migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php');
    $migration->up();
    $this->assertDatabaseHas('iomdms.system_users', ['user_id' => $id, 'account_status' => 'deactivated']);
    expect($driver->fresh()->remember_token)->not->toBe($remember);
    expect(Password::broker()->tokenExists($driver, $token))->toBeFalse();
    $this->assertDatabaseCount('iomdms.audit_logs', 1);
    $this->assertDatabaseHas('iomdms.audit_logs', ['entity_id' => $id, 'action' => 'account.deactivated']);
});
