<?php

use App\Actions\IomdmsDatabase;
use App\Actions\RebuildLocalIomdms;
use Illuminate\Database\PostgresConnection;
use Tests\TestCase;

uses(TestCase::class);

function localRebuildSettings(array $changes = []): array
{
    return array_replace(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432,
        'database' => 'iomdms', 'search_path' => 'public'], $changes);
}

test('local rebuild rejects unexpected configured targets before opening a connection', function (array $changes) {
    $this->app->detectEnvironment(fn (): string => 'local');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getConfig')->once()->withNoArgs()->andReturn(localRebuildSettings($changes));
    $connection->shouldNotReceive('selectOne');

    expect(fn () => RebuildLocalIomdms::assertConnection($connection))->toThrow(RuntimeException::class);
})->with([
    [['host' => 'localhost']], [['host' => 'ep-fixture.neon.tech']], [['port' => 5433]],
    [['database' => 'iomdms_test']], [['database' => 'iomdms_vismal_demo']], [['search_path' => 'iomdms,public']],
    [['driver' => 'sqlite']], [['connect_via_database' => 'other']], [['connect_via_port' => 5433]],
    [['url' => 'postgresql://fixture:synthetic@ep-fixture.neon.tech/iomdms']],
]);

test('local rebuild rejects a mismatched live server even with matching configuration', function (array $changes) {
    $this->app->detectEnvironment(fn (): string => 'local');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getConfig')->once()->andReturn(localRebuildSettings());
    $connection->shouldReceive('selectOne')->once()->andReturn((object) array_replace([
        'database' => 'iomdms', 'host' => '127.0.0.1', 'port' => 5432, 'search_path' => 'public',
    ], $changes));

    expect(fn () => RebuildLocalIomdms::assertConnection($connection))->toThrow(RuntimeException::class);
})->with([[['database' => 'another']], [['host' => '192.168.1.2']], [['port' => 5433]], [['search_path' => 'another']]]);

test('ordinary migrations cannot alter iomdms without transaction-scoped rebuild approval', function () {
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('scalar')->with('SELECT current_database()')->andReturn('iomdms');

    expect(fn () => IomdmsDatabase::assertIdentityMigrationTarget($connection))->toThrow(RuntimeException::class);
});

test('only the approved active connection may migrate during a local rebuild', function () {
    $this->app->detectEnvironment(fn (): string => 'local');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('scalar')->with('SELECT current_database()')->andReturn('iomdms');
    $connection->shouldReceive('transactionLevel')->andReturn(1);
    $connection->shouldReceive('getConfig')->andReturn(localRebuildSettings());
    $connection->shouldReceive('selectOne')->andReturn((object) ['database' => 'iomdms', 'host' => '127.0.0.1', 'port' => 5432, 'search_path' => 'public']);
    config(['iomdms.local_rebuild_connection' => $connection]);

    IomdmsDatabase::assertIdentityMigrationTarget($connection);
    config(['iomdms.local_rebuild_connection' => null]);
    expect(fn () => IomdmsDatabase::assertIdentityMigrationTarget($connection))->toThrow(RuntimeException::class);
});

test('rebuild flag rejects conflicting modes before resolving any database', function () {
    $this->artisan('iomdms:database', ['--database' => 'iomdms', '--rebuild-local' => true, '--upgrade' => true])
        ->assertExitCode(1);
});
