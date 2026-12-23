<?php

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshIomdmsDatabase;
use Tests\TestCase;

uses(TestCase::class);

test('reset stops when PostgreSQL reports a different database than the configured test name', function () {
    config(['database.testing_existing_schema' => false]);
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->expects('getDriverName')->andReturn('pgsql');
    $connection->expects('getDatabaseName')->andReturn('iomdms_test');
    $connection->expects('scalar')->with('SELECT current_database()')->andReturn('iomdms');
    $connection->shouldNotReceive('unprepared');
    DB::shouldReceive('connection')->once()->andReturn($connection);

    $initializer = new class('initializeSchema') extends TestCase
    {
        use RefreshIomdmsDatabase {
            migrateDatabases as public initializeSchema;
        }
    };

    expect(fn () => $initializer->initializeSchema())->toThrow(RuntimeException::class, 'Database reset requires');
});

test('existing-schema test mode refuses a missing migration without issuing DDL', function () {
    config(['database.testing_existing_schema' => true]);
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->expects('getDriverName')->andReturn('pgsql');
    $connection->expects('getDatabaseName')->andReturn('iomdms_test');
    $connection->expects('scalar')->with('SELECT current_database()')->andReturn('iomdms_test');
    $connection->expects('getConfig')->with('host')->andReturn('127.0.0.1');
    $connection->expects('getConfig')->with('port')->andReturn('5432');
    $connection->expects('scalar')->with('SELECT host(inet_server_addr())')->andReturn('127.0.0.1');
    $connection->expects('scalar')->with('SELECT inet_server_port()')->andReturn(5432);
    $connection->expects('table')->with('public.migrations')->andReturn(new class
    {
        public function pluck(string $column): Collection
        {
            return collect(['2026_11_17_135029_add_fortify_columns_to_system_users_table']);
        }
    });
    $connection->shouldNotReceive('unprepared');
    $connection->shouldNotReceive('statement');
    DB::shouldReceive('connection')->once()->andReturn($connection);
    $initializer = new class('initializeSchema') extends TestCase
    {
        use RefreshIomdmsDatabase {
            migrateDatabases as public initializeSchema;
        }
    };

    expect(fn () => $initializer->initializeSchema())->toThrow(RuntimeException::class, 'no automatic migration or reset');
});

test('existing-schema tests reject remote configuration before opening a database connection', function () {
    config(['database.testing_existing_schema' => true]);
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->expects('getConfig')->with('host')->andReturn('ep-fixture.neon.tech');
    $connection->shouldNotReceive('scalar');
    $connection->shouldNotReceive('unprepared');
    DB::shouldReceive('connection')->once()->andReturn($connection);
    $initializer = new class('initializeSchema') extends TestCase
    {
        use RefreshIomdmsDatabase {
            migrateDatabases as public initializeSchema;
        }
    };

    expect(fn () => $initializer->initializeSchema())->toThrow(RuntimeException::class, 'verified loopback');
});
