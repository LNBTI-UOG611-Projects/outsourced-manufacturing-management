<?php

use App\Models\NetType;
use App\Models\User;
use App\NetTypeStatus;
use App\UserRole;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

test('PostgreSQL rejects case-insensitive inserts and renames even outside request validation', function () {
    $original = NetType::query()->create(['type_name' => 'Cargo Net', 'unit_mfg_price' => '125.50']);
    $other = NetType::query()->create(['type_name' => 'Heavy Net', 'unit_mfg_price' => '200.00']);

    expect(fn () => DB::transaction(fn () => DB::table('iomdms.net_types')->insert([
        'type_name' => 'CARGO net',
        'unit_mfg_price' => '50.00',
    ])))->toThrow(UniqueConstraintViolationException::class, 'uq_net_types_name_ci');

    expect(fn () => DB::transaction(fn () => $other->update(['type_name' => 'cargo NET'])))
        ->toThrow(UniqueConstraintViolationException::class, 'uq_net_types_name_ci');

    expect(NetType::query()->count())->toBe(2)
        ->and($original->refresh()->type_name)->toBe('Cargo Net')
        ->and($other->refresh()->type_name)->toBe('Heavy Net');
});

test('a name taken after validation returns a name error and rolls back the failed catalog write', function (string $method, array $changes) {
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    $original = NetType::query()->create(['type_name' => 'Original Net', 'unit_mfg_price' => '125.50']);
    $verb = $method === 'POST' ? 'insert into' : 'update';
    $collisionInjected = false;
    $connection = DB::connection();

    // Stage the competing name after the validator's SELECT, immediately before the real PostgreSQL write.
    $connection->beforeExecuting(function (string $sql) use ($verb, &$collisionInjected): void {
        if ($collisionInjected || ! str_starts_with($sql, $verb.' "iomdms"."net_types"')) {
            return;
        }

        $collisionInjected = true;
        DB::table('iomdms.net_types')->insert(['type_name' => 'TAKEN NET', 'unit_mfg_price' => '1.00']);
    });

    $endpoint = $method === 'POST'
        ? route('manager.net-types.store')
        : route('manager.net-types.update', $original);

    $this->actingAs($manager)
        ->json($method, $endpoint, ['type_name' => 'Taken Net', 'unit_mfg_price' => '250.00', ...$changes]
            + ($method === 'PATCH' ? ['expected_unit_mfg_price' => '125.50'] : []))
        ->assertUnprocessable()
        ->assertJsonPath('errors.type_name.0', 'A net type with this name already exists.');

    expect($collisionInjected)->toBeTrue()
        ->and(NetType::query()->count())->toBe(1)
        ->and($original->refresh()->type_name)->toBe('Original Net')
        ->and($original->unit_mfg_price)->toBe('125.50')
        ->and($original->status)->toBe(NetTypeStatus::Active);
})->with([
    'create' => ['POST', []],
    'rename' => ['PATCH', []],
    'rename with status change' => ['PATCH', ['status' => 'inactive']],
]);

test('an unrelated unique index violation is not converted to a net type name error', function () {
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    $original = NetType::query()->create(['type_name' => 'Original Net', 'unit_mfg_price' => '125.50']);
    $collisionInjected = false;

    DB::connection()->beforeExecuting(function (string $sql) use ($original, &$collisionInjected): void {
        if ($collisionInjected || ! str_starts_with($sql, 'insert into "iomdms"."net_types"')) {
            return;
        }

        $collisionInjected = true;
        DB::table('iomdms.net_types')->insert([
            'net_type_id' => $original->net_type_id,
            'type_name' => 'Another Net',
            'unit_mfg_price' => '1.00',
        ]);
    });

    $this->withoutExceptionHandling()->actingAs($manager);

    expect(fn () => $this->postJson(route('manager.net-types.store'), [
        'type_name' => 'New Net',
        'unit_mfg_price' => '50.00',
    ]))->toThrow(UniqueConstraintViolationException::class, 'net_types_pkey');
});

test('the unique name migration works on fresh and pre-index schemas without changing records', function (bool $legacy) {
    $migration = require database_path('migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php');
    $existing = NetType::query()->create(['type_name' => 'Existing Net', 'unit_mfg_price' => '125.50']);
    $existing->forceFill(['status' => NetTypeStatus::Inactive])->save();
    $before = $existing->refresh()->getAttributes();

    if ($legacy) {
        $migration->down();
    }

    $migration->up();
    $migration->up();

    expect($existing->refresh()->getAttributes())->toBe($before)
        ->and(NetType::query()->count())->toBe(1);
    expect(fn () => DB::transaction(fn () => NetType::query()->create([
        'type_name' => 'EXISTING net',
        'unit_mfg_price' => '50.00',
    ])))->toThrow(UniqueConstraintViolationException::class, 'uq_net_types_name_ci');
})->with(['fresh' => false, 'legacy' => true]);

test('the migration reports duplicate groups and leaves every record in place', function () {
    $migration = require database_path('migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php');
    $migration->down();
    $first = NetType::query()->create(['type_name' => 'Existing Net', 'unit_mfg_price' => '125.50']);
    $second = NetType::query()->create(['type_name' => 'EXISTING net', 'unit_mfg_price' => '200.00']);
    $before = NetType::query()->orderBy('net_type_id')->get()->toArray();

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, '"normalized_name":"existing net","duplicate_count":2');

    expect(NetType::query()->orderBy('net_type_id')->get()->toArray())->toBe($before)
        ->and($first->fresh())->not->toBeNull()
        ->and($second->fresh())->not->toBeNull()
        ->and(DB::scalar("SELECT to_regclass('iomdms.uq_net_types_name_ci')"))->toBeNull();
});

test('overlapping PostgreSQL inserts allow only one case variant to succeed', function () {
    if (! extension_loaded('pgsql')) {
        $this->markTestSkipped('The native pgsql extension is required for asynchronous PostgreSQL queries.');
    }

    $config = DB::connection()->getConfig();
    $parameters = [
        'host' => $config['host'],
        'port' => $config['port'],
        'dbname' => 'iomdms_test',
        'user' => $config['username'],
        'password' => $config['password'],
        'sslmode' => $config['sslmode'],
        'connect_timeout' => 5,
    ];
    $connectionString = collect($parameters)
        ->map(fn ($value, string $key) => $key."='".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value)."'")
        ->implode(' ');
    $connect = static function () use ($connectionString): Connection {
        $connection = @pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);
        if (! $connection || pg_fetch_result(pg_query($connection, 'SELECT current_database()'), 0, 0) !== 'iomdms_test') {
            throw new RuntimeException('Concurrent write test requires a verified iomdms_test connection.');
        }

        return $connection;
    };

    $writer = $connect();
    $contender = $connect();
    $fixtureId = (string) Str::uuid();
    $name = 'Race net '.$fixtureId;
    $committed = false;
    $pending = false;

    try {
        pg_query($writer, 'BEGIN');
        pg_query_params($writer, 'INSERT INTO iomdms.net_types (net_type_id, type_name, unit_mfg_price) VALUES ($1, $2, 1)', [$fixtureId, $name]);

        pg_query($contender, 'BEGIN');
        pg_query($contender, "SET LOCAL statement_timeout = '10s'");
        $pending = pg_send_query_params($contender, 'INSERT INTO iomdms.net_types (type_name, unit_mfg_price) VALUES ($1, 1)', [strtoupper($name)]);
        expect($pending)->toBeTrue();

        // Wait until PostgreSQL confirms that the second insert is blocked by the first.
        $deadline = microtime(true) + 5;
        do {
            $blocking = pg_query_params($writer, 'SELECT $1::integer = ANY(pg_blocking_pids($2::integer))', [
                pg_get_pid($writer),
                pg_get_pid($contender),
            ]);
            $waiting = pg_fetch_result($blocking, 0, 0) === 't';
            if (! $waiting) {
                usleep(10000);
            }
        } while (! $waiting && microtime(true) < $deadline);
        expect($waiting)->toBeTrue();

        pg_query($writer, 'COMMIT');
        $committed = true;
        $result = pg_get_result($contender);
        expect($result)->toBeInstanceOf(Result::class);
        expect(pg_result_error_field($result, PGSQL_DIAG_SQLSTATE))->toBe('23505')
            ->and(pg_result_error_field($result, PGSQL_DIAG_CONSTRAINT_NAME))->toBe('uq_net_types_name_ci');

        $count = pg_query_params($writer, 'SELECT count(*) FROM iomdms.net_types WHERE lower(type_name) = lower($1)', [$name]);
        expect(pg_fetch_result($count, 0, 0))->toBe('1');
    } finally {
        if ($committed) {
            pg_query_params($writer, 'DELETE FROM iomdms.net_types WHERE net_type_id = $1', [$fixtureId]);
        } else {
            pg_query($writer, 'ROLLBACK');
        }
        if ($pending) {
            while (pg_get_result($contender) !== false) {
                // Drain the asynchronous result before rolling back.
            }
        }
        pg_query($contender, 'ROLLBACK');
        pg_close($contender);
        pg_close($writer);
    }
});
