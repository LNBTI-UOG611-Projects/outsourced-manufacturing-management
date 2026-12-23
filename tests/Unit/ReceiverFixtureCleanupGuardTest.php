<?php

use Illuminate\Database\PostgresConnection;
use Tests\TestCase;

uses(TestCase::class);

require_once __DIR__.'/../Support/ReceiverCustodyFixtures.php';

test('receiver fixture cleanup never alters a mismatched or preserved database', function (string $configured, string $actual) {
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getDatabaseName')->andReturn($configured);
    $connection->shouldReceive('scalar')->with('SELECT current_database()')->andReturn($actual);
    $connection->shouldNotReceive('statement');
    $connection->shouldNotReceive('transaction');

    expect(fn () => cleanupReceiverCustodyFixtures($connection, fn () => throw new RuntimeException('Must not run')))
        ->toThrow(RuntimeException::class, 'verified isolated iomdms_test');
})->with([
    ['iomdms_shared', 'iomdms_shared'], ['iomdms_vismal_demo', 'iomdms_vismal_demo'],
    ['iomdms', 'iomdms'], ['iomdms_test', 'iomdms_shared'],
]);

test('receiver fixture cleanup is unavailable outside the testing environment', function () {
    app()->instance('env', 'production');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldNotReceive('statement');
    $connection->shouldNotReceive('transaction');
    try {
        expect(fn () => cleanupReceiverCustodyFixtures($connection, fn () => null))
            ->toThrow(RuntimeException::class, 'verified isolated iomdms_test');
    } finally {
        app()->instance('env', 'testing');
    }
});
