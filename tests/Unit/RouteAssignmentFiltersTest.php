<?php

use App\Distribution\RouteAssignmentFilters;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('delivery weeks follow the zone day and use exclusive boundaries across the year', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo'));
    $selection = app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', ['week' => 'upcoming']), 1, []);
    expect($selection['weeks']['current'])->toBe(['start' => '2026-12-21', 'end' => '2026-12-28'])
        ->and($selection['viewingPeriod'])->toBe(['start' => '2026-12-28', 'end' => '2027-01-04']);
    $wednesday = app(RouteAssignmentFilters::class)->resolve(Request::create('/'), 3, []);
    expect($wednesday['weeks']['upcoming']['start'])->toBe('2026-12-23');
});

test('previous weeks contain actual historical dates grouped newest first while preserving combined filters', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Colombo'));
    $selection = app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', [
        'search' => '  Renuka ', 'status' => 'proposed', 'optimization' => 'not_optimized', 'week' => 'previous']), 1,
        ['2026-12-01', '2026-12-08', '2026-12-09', '2026-12-15', '2026-12-28']);
    expect(array_column($selection['weeks']['previous'], 'start'))->toBe(['2026-12-14', '2026-12-07', '2026-11-30'])
        ->and($selection['filters'])->toBe(['search' => 'Renuka', 'status' => 'proposed', 'optimization' => 'not_optimized', 'week' => 'previous', 'week_start' => '2026-12-14'])
        ->and($selection['viewingPeriod'])->toBe(['start' => '2026-12-14', 'end' => '2026-12-21']);
});

test('all weeks has no date filter and missing zone or history has a safe empty period', function () {
    $filters = app(RouteAssignmentFilters::class);
    expect($filters->resolve(Request::create('/'), 1, [])['viewingPeriod'])->toBeNull()
        ->and($filters->resolve(Request::create('/', 'GET', ['week' => 'previous']), 1, [])['viewingPeriod'])->toBeNull()
        ->and($filters->resolve(Request::create('/', 'GET', ['week' => 'current']), null, [])['viewingPeriod'])->toBeNull();
});

test('unsupported lifecycle optimization or fabricated historical weeks are rejected', function (array $query) {
    expect(fn () => app(RouteAssignmentFilters::class)->resolve(Request::create('/', 'GET', $query), 1, []))->toThrow(ValidationException::class);
})->with([[['status' => 'rejected']], [['optimization' => 'succeeded']], [['week' => 'invalid']], [['week' => 'previous', 'week_start' => '2020-01-06']]]);
