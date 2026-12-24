<?php

use App\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);
afterEach(fn () => CarbonImmutable::setTestNow());

test('disabled business clock follows real Asia Colombo time without replacing Carbon globally', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T22:00:00+05:30'));
    config(['business_clock.enabled' => false]);
    expect(app(BusinessClock::class)->now()->toDateTimeString())->toBe('2026-12-23 22:00:00')->and(app(BusinessClock::class)->state()['enabled'])->toBeFalse();
});
test('test clock requires explicit isolated test opt in and debug mode', function () {
    config(['business_clock.enabled' => true, 'business_clock.datetime' => '2026-12-28 08:00:00', 'business_clock.allow_in_tests' => false, 'app.debug' => true]);
    expect(app(BusinessClock::class)->state()['enabled'])->toBeFalse();
    config(['business_clock.allow_in_tests' => true]);
    expect(app(BusinessClock::class)->now()->toDateTimeString())->toBe('2026-12-28 08:00:00');
    config(['app.debug' => false]);
    expect(app(BusinessClock::class)->state()['enabled'])->toBeFalse();
});
test('invalid simulated calendar dates fail closed', function (string $datetime) {
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'app.debug' => true, 'business_clock.datetime' => $datetime]);
    expect(app(BusinessClock::class)->state()['enabled'])->toBeFalse();
    expect(fn () => app(BusinessClock::class)->assertWritable())->toThrow(ValidationException::class);
})->with(['2026-02-30 08:00:00', '2026-12-28 25:00:00', 'invalid', '2026-12-28']);
test('Neon and unapproved local databases reject simulated mutations before connecting', function (string $host, string $database) {
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'app.debug' => true, 'business_clock.datetime' => '2026-12-28 08:00:00']);
    $connection = new PostgresConnection(fn () => throw new RuntimeException('No network connection allowed.'), $database, '', ['host' => $host, 'port' => '5432']);
    DB::shouldReceive('connection')->andReturn($connection);
    expect(fn () => app(BusinessClock::class)->assertWritable())->toThrow(ValidationException::class);
})->with([['shared.neon.tech', 'iomdms_shared'], ['127.0.0.1', 'iomdms_shared'], ['127.0.0.1', 'iomdms'], ['127.0.0.1', 'iomdms_vismal_demo']]);
test('production refuses requested simulated time even if debug and test flags are forged', function () {
    $this->app->instance('env', 'production');
    config(['business_clock.enabled' => true, 'business_clock.allow_in_tests' => true, 'app.debug' => true, 'business_clock.datetime' => '2026-12-28 08:00:00']);
    DB::shouldReceive('connection')->never();
    expect(app(BusinessClock::class)->state()['enabled'])->toBeFalse();
    expect(fn () => app(BusinessClock::class)->assertWritable())->toThrow(ValidationException::class);
});

test('local simulation excludes preserved manual and automated databases', function (string $database) {
    $this->app->instance('env', 'local');
    $connection = new PostgresConnection(fn () => throw new RuntimeException('No database connection allowed.'), $database, '', ['host' => '127.0.0.1', 'port' => '5432']);
    DB::shouldReceive('connection')->andReturn($connection);
    expect(app(BusinessClock::class)->localDatabaseAllowed())->toBeFalse();
})->with(['iomdms_avishka_manual', 'iomdms_test', 'iomdms']);

test('dedicated local journey demo requires verified server identity', function (string $actualHost, bool $expected) {
    $this->app->instance('env', 'local');
    $connection = Mockery::mock(PostgresConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getConfig')->with('host')->andReturn('127.0.0.1');
    $connection->shouldReceive('getConfig')->with('port')->andReturn('5432');
    $connection->shouldReceive('getDatabaseName')->andReturn('iomdms_avishka_journey_demo');
    $connection->shouldReceive('scalar')->with('select current_database()')->andReturn('iomdms_avishka_journey_demo');
    $connection->shouldReceive('scalar')->with('select host(inet_server_addr())')->andReturn($actualHost);
    $connection->shouldReceive('scalar')->with('select inet_server_port()')->zeroOrMoreTimes()->andReturn(5432);
    DB::shouldReceive('connection')->andReturn($connection);
    expect(app(BusinessClock::class)->localDatabaseAllowed())->toBe($expected);
})->with([['127.0.0.1', true], ['10.0.0.1', false]]);
