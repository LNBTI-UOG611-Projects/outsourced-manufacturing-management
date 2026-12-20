<?php

use App\Actions\IomdmsDatabase;
use Illuminate\Database\PostgresConnection;
use Tests\TestCase;

uses(TestCase::class);

test('demo authorization never permits initialization or another protected target', function (string $database) {
    $this->artisan('iomdms:database', ['--database' => $database, '--authorize-demo-upgrade' => true])->assertFailed();
    $this->artisan('iomdms:database', ['--database' => $database, '--upgrade' => true])->assertFailed();
    if ($database !== 'iomdms_vismal_demo') {
        $this->artisan('iomdms:database', ['--database' => $database, '--upgrade' => true, '--authorize-demo-upgrade' => true])->assertFailed();
    }
})->with(['iomdms', 'iomdms_test', 'iomdms_vismal_demo', 'postgres', 'template0', 'template1']);

test('demo upgrade authorization is unavailable outside the local environment', function () {
    $this->artisan('iomdms:database', ['--database' => 'iomdms_vismal_demo', '--upgrade' => true, '--authorize-demo-upgrade' => true])->assertFailed();
    expect(config('iomdms.authorized_demo_upgrade'))->toBeNull();
});

test('identity migration rejects the original database even with demo authorization', function () {
    config(['iomdms.authorized_demo_upgrade' => true]);
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->expects('getDriverName')->andReturn('pgsql');
    $connection->expects('scalar')->with('SELECT current_database()')->andReturn('iomdms');
    expect(fn () => IomdmsDatabase::assertIdentityMigrationTarget($connection))->toThrow(RuntimeException::class, 'preserved development');
});

test('identity migration requires an explicit demo authorization', function () {
    $this->app->instance('env', 'local');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->expects('getDriverName')->andReturn('pgsql');
    $connection->expects('scalar')->with('SELECT current_database()')->andReturn('iomdms_vismal_demo');
    expect(fn () => IomdmsDatabase::assertIdentityMigrationTarget($connection))->toThrow(RuntimeException::class, 'forbidden');
});

test('authorized identity upgrade requires a matching local live connection', function (string $configured, string $host, string $server, bool $allowed) {
    $this->app->instance('env', 'local');
    config(['iomdms.authorized_demo_upgrade' => true]);
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('scalar')->with('SELECT current_database()')->andReturn('iomdms_vismal_demo');
    $connection->shouldReceive('getDatabaseName')->andReturn($configured);
    $connection->shouldReceive('getConfig')->with('host')->andReturn($host);
    $connection->shouldReceive('getConfig')->with('port')->andReturn('5432');
    $connection->shouldReceive('scalar')->with('SELECT host(inet_server_addr())')->andReturn($server);
    if (! $allowed) {
        expect(fn () => IomdmsDatabase::assertIdentityMigrationTarget($connection))->toThrow(RuntimeException::class, 'verified loopback');

        return;
    }
    IomdmsDatabase::assertIdentityMigrationTarget($connection);
    expect(true)->toBeTrue();
})->with([
    ['iomdms_vismal_demo', '127.0.0.1', '127.0.0.1', true],
    ['iomdms', '127.0.0.1', '127.0.0.1', false],
    ['iomdms_vismal_demo', 'remote.example', '127.0.0.1', false],
    ['iomdms_vismal_demo', '127.0.0.1', '192.0.2.1', false],
]);
