<?php

use App\Manufacturing\LegacyMissingNetReconciliation;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

test('legacy reconciliation rejects remote and preserved databases before connecting or writing', function (string $host, string $database) {
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getConfig')->with('host')->andReturn($host);
    $connection->shouldReceive('getConfig')->with('port')->andReturn('5432');
    $connection->shouldReceive('getDatabaseName')->andReturn($database);
    $connection->shouldReceive('selectOne')->never();
    $connection->shouldReceive('getPdo')->never();
    DB::shouldReceive('connection')->once()->andReturn($connection);
    DB::shouldReceive('transaction')->never();
    expect(fn () => app(LegacyMissingNetReconciliation::class)->execute())->toThrow(RuntimeException::class);
})->with([
    ['isolated-example.neon.tech', 'iomdms_shared'],
    ['127.0.0.1', 'iomdms'],
    ['127.0.0.1', 'iomdms_avishka_manual'],
    ['127.0.0.1', 'iomdms_vismal_demo'],
]);
