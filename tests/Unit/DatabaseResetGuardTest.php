<?php

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshIomdmsDatabase;
use Tests\TestCase;

uses(TestCase::class);

test('reset stops when PostgreSQL reports a different database than the configured test name', function () {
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
