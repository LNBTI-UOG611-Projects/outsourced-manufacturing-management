<?php

use App\Distribution\RouteAssignmentFilters;
use App\Manufacturing\DeliveryStockPlanning;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('every weekday plans the next Monday through Sunday without a zone-specific day', function (int $weekday) {
    $today = CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo')->addDays($weekday - 1);
    $period = app(DeliveryStockPlanning::class)->upcoming($today);
    expect($period)->toBe(['start' => '2026-12-28', 'end' => '2027-01-04']);
    expect(CarbonImmutable::parse($period['end'])->subDay()->isSunday())->toBeTrue();
})->with(range(1, 7));

test('delivery weeks follow Monday and use exclusive boundaries across the year', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo'));
    $selection = app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', ['week' => 'upcoming']), true, []);
    expect($selection['weeks']['current'])->toBe(['start' => '2026-12-21', 'end' => '2026-12-28'])
        ->and($selection['viewingPeriod'])->toBe(['start' => '2026-12-28', 'end' => '2027-01-04']);
    $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00:00', 'Asia/Colombo'));
    $yearBoundary = app(RouteAssignmentFilters::class)->resolve(Request::create('/'), true, []);
    expect($yearBoundary['weeks']['upcoming']['start'])->toBe('2027-01-04');
});

test('previous weeks contain actual historical dates grouped newest first while preserving combined filters', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo'));
    $selection = app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', [
        'search' => '  Renuka ', 'status' => 'proposed', 'optimization' => 'not_optimized', 'week' => 'previous']), true,
        ['2026-12-01', '2026-12-08', '2026-12-09', '2026-12-15', '2026-12-28']);
    expect(array_column($selection['weeks']['previous'], 'start'))->toBe(['2026-12-14', '2026-12-07', '2026-11-30'])
        ->and($selection['filters'])->toBe(['search' => 'Renuka', 'status' => 'proposed', 'optimization' => 'not_optimized', 'week' => 'previous', 'week_start' => '2026-12-14'])
        ->and($selection['viewingPeriod'])->toBe(['start' => '2026-12-14', 'end' => '2026-12-21']);
});

test('all weeks has no date filter and missing zone or history has a safe empty period', function () {
    $filters = app(RouteAssignmentFilters::class);
    expect($filters->resolve(Request::create('/'), true, [])['viewingPeriod'])->toBeNull()
        ->and($filters->resolve(Request::create('/', 'GET', ['week' => 'previous']), true, [])['viewingPeriod'])->toBeNull()
        ->and($filters->resolve(Request::create('/', 'GET', ['week' => 'current']), false, [])['viewingPeriod'])->toBeNull();
});

test('unsupported lifecycle optimization or fabricated historical weeks are rejected', function (array $query) {
    expect(fn () => app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', $query), true, []))->toThrow(ValidationException::class);
})->with([[['status' => 'rejected']], [['optimization' => 'succeeded']], [['week' => 'invalid']], [['week' => 'previous', 'week_start' => '2020-01-06']]]);
