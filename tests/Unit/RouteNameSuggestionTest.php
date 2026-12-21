<?php

use App\Distribution\RouteNameSuggestion;
use App\Distribution\RoutePlanInput;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

test('empty delivery dates start at R01 and use the assigned zone and readable date', function () {
    expect((new RouteNameSuggestion)->next('Veyangoda', '2026-12-28', [], 0))->toBe('Veyangoda – 28 Dec 2026 – R01');
});

test('existing names advance numbering without reusing gaps or cancelled route names', function () {
    $names = ['Veyangoda – 28 Dec 2026 – R01', 'Veyangoda – 28 Dec 2026 – R03'];
    expect((new RouteNameSuggestion)->next('Veyangoda', '2026-12-28', $names, 2))->toBe('Veyangoda – 28 Dec 2026 – R04');
});

test('manually named routes for the same date still count towards the sequence', function () {
    expect((new RouteNameSuggestion)->next('Veyangoda', '2026-12-28', ['Morning delivery', 'Afternoon delivery'], 2))
        ->toBe('Veyangoda – 28 Dec 2026 – R03');
});

test('numbering resets independently for another delivery date and supports numbers above 99', function () {
    $names = ['Veyangoda – 28 Dec 2026 – R99'];
    $naming = new RouteNameSuggestion;
    expect($naming->next('Veyangoda', '2026-12-28', $names, 1))->toBe('Veyangoda – 28 Dec 2026 – R100')
        ->and($naming->next('Veyangoda', '2027-01-04', $names, 0))->toBe('Veyangoda – 04 Jan 2027 – R01');
});

test('case and whitespace do not allow an existing suggested name to be reused', function () {
    expect((new RouteNameSuggestion)->next('Veyangoda', '2026-12-28', [' veyangoda – 28 dec 2026 – r01 '], 0))
        ->toBe('Veyangoda – 28 Dec 2026 – R02');
});

test('a stale automatic suggestion is recalculated from the latest committed names at allocation', function () {
    $naming = new RouteNameSuggestion;
    $firstSuggestion = $naming->next('Veyangoda', '2026-12-28', [], 0);
    $secondSuggestion = $firstSuggestion;
    $firstSaved = $naming->resolve($firstSuggestion, true, 'Veyangoda', '2026-12-28', [], 0);
    $secondSaved = $naming->resolve($secondSuggestion, true, 'Veyangoda', '2026-12-28', [$firstSaved], 1);
    expect($firstSaved)->toBe('Veyangoda – 28 Dec 2026 – R01')
        ->and($secondSaved)->toBe('Veyangoda – 28 Dec 2026 – R02');
});

test('a unique manual customization is preserved and an existing custom name is rejected', function () {
    $naming = new RouteNameSuggestion;
    expect($naming->resolve('  Morning delivery  ', false, 'Veyangoda', '2026-12-28', ['Afternoon delivery'], 1))->toBe('Morning delivery');
    expect(fn () => $naming->resolve(' morning DELIVERY ', false, 'Veyangoda', '2026-12-28', ['Morning delivery'], 1))
        ->toThrow(ValidationException::class);
});

test('name allocation does not silently truncate long names or overflow an existing number', function () {
    $naming = new RouteNameSuggestion;
    expect(fn () => $naming->next(str_repeat('a', 180), '2026-12-28', [], 0))->toThrow(ValidationException::class);
    expect(fn () => $naming->next('Veyangoda', '2026-12-28', ['Veyangoda – 28 Dec 2026 – R99999999999999999999'], 1))->toThrow(ValidationException::class);
});

test('name mode is validated and defaults to preserving manual names for older clients', function () {
    $payload = ['route_name' => 'Manual name', 'driver_id' => '00000000-0000-4000-8000-000000000001',
        'schedule_date' => '2026-12-28', 'worker_ids' => ['00000000-0000-4000-8000-000000000002']];
    expect(RoutePlanInput::validate(Request::create('/', 'POST', $payload))['name_automatic'])->toBeFalse()
        ->and(RoutePlanInput::validate(Request::create('/', 'POST', [...$payload, 'name_automatic' => true]))['name_automatic'])->toBeTrue();
    expect(fn () => RoutePlanInput::validate(Request::create('/', 'POST', [...$payload, 'name_automatic' => 'invalid'])))->toThrow(ValidationException::class);
});
