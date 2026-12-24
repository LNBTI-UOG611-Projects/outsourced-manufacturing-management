<?php

use App\Distribution\DriverStopArrival;
use Carbon\CarbonImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('GPS policy rejects stale future inaccurate and distant readings', function (array $change) {
    $now = CarbonImmutable::parse('2026-12-07T08:00:00+05:30');
    $reading = array_replace(['latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 10, 'captured_at' => $now->toIso8601String()], $change);
    expect(fn () => DriverStopArrival::check($reading, 7.15, 80.05, $now))->toThrow(ValidationException::class);
})->with([
    [['accuracy' => 50.01]], [['captured_at' => '2026-12-07T07:58:59+05:30']], [['captured_at' => '2026-12-07T08:00:01+05:30']], [['latitude' => 7.151]],
]);
test('GPS policy accepts inclusive accuracy and freshness limits', function () {
    $now = CarbonImmutable::parse('2026-12-07T08:00:00+05:30');
    expect(DriverStopArrival::check(['latitude' => 7.15, 'longitude' => 80.05, 'accuracy' => 50, 'captured_at' => $now->subSeconds(60)->toIso8601String()], 7.15, 80.05, $now))->toBe(0.0);
});
test('simulation never connects to Neon or an unapproved database even with a server flag', function (string $host, string $database) {
    config(['driver_journey.simulate_arrival' => true]);
    $connection = new PostgresConnection(fn () => throw new RuntimeException('No database query permitted.'), $database, '', ['host' => $host, 'port' => '5432']);
    DB::shouldReceive('connection')->once()->andReturn($connection);
    expect(app(DriverStopArrival::class)->simulationAllowed())->toBeFalse();
})->with([['shared.neon.tech', 'iomdms_shared'], ['127.0.0.1', 'iomdms_shared'], ['127.0.0.1', 'iomdms'], ['127.0.0.1', 'iomdms_vismal_demo']]);
test('production simulation fails before opening any database connection', function () {
    config(['driver_journey.simulate_arrival' => true]);
    $this->app->instance('env', 'production');
    DB::shouldReceive('connection')->never();
    expect(app(DriverStopArrival::class)->simulationAllowed())->toBeFalse();
});
