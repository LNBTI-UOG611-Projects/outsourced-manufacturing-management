<?php

use App\Distribution\RoutePlanInput;
use App\Distribution\SupervisorRoutePlanning;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

function routePlanPayload(): array
{
    return ['route_name' => ' Veyangoda Monday ', 'driver_id' => 'C1A95306-07CB-4157-88E4-89A9F9EF9C2D',
        'schedule_date' => '2026-12-28', 'worker_ids' => ['18D9EC51-A7E2-43FF-B301-973642427094', '00000000-0000-4000-8000-000000000002']];
}

test('editing requires both original route and assignment versions and preserves stop order', function () {
    $payload = [...routePlanPayload(), 'expected' => ['route' => '42', 'assignment' => '43']];
    $result = RoutePlanInput::validate(Request::create('/', 'PATCH', $payload), true);
    expect($result['expected'])->toBe($payload['expected'])->and($result['worker_ids'][0])->toBe(strtolower($payload['worker_ids'][0]));
    unset($payload['expected']['assignment']);
    expect(fn () => RoutePlanInput::validate(Request::create('/', 'PATCH', $payload), true))->toThrow(ValidationException::class);
});

test('route input preserves selected stop order and normalizes identifiers without storing billing fields', function () {
    $data = RoutePlanInput::validate(Request::create('/', 'POST', routePlanPayload()));
    expect($data['route_name'])->toBe('Veyangoda Monday')
        ->and($data['driver_id'])->toBe('c1a95306-07cb-4157-88e4-89a9f9ef9c2d')
        ->and($data['worker_ids'])->toBe(['18d9ec51-a7e2-43ff-b301-973642427094', '00000000-0000-4000-8000-000000000002']);
});

test('route input rejects invalid stops dates and names before mutation', function (array $changes, string $field) {
    DB::shouldReceive('transaction')->never();
    try {
        RoutePlanInput::validate(Request::create('/', 'POST', array_replace(routePlanPayload(), $changes)));
        $this->fail('Expected validation failure.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
})->with([
    'no Workers' => [['worker_ids' => []], 'worker_ids'],
    'duplicate Worker with different case' => [['worker_ids' => ['18D9EC51-A7E2-43FF-B301-973642427094', '18d9ec51-a7e2-43ff-b301-973642427094']], 'worker_ids.0'],
    'non-list stop order' => [['worker_ids' => ['first' => '18d9ec51-a7e2-43ff-b301-973642427094']], 'worker_ids'],
    'invalid Worker' => [['worker_ids' => ['not-a-uuid']], 'worker_ids.0'],
    'empty name' => [['route_name' => '   '], 'route_name'],
    'long name' => [['route_name' => str_repeat('a', 181)], 'route_name'],
    'invalid date' => [['schedule_date' => '2026-02-30'], 'schedule_date'],
    'invalid Driver' => [['driver_id' => 'invalid'], 'driver_id'],
]);

test('route input rejects client control of authorization vehicle agreements and optimization', function (string $field) {
    DB::shouldReceive('transaction')->never();
    expect(fn () => RoutePlanInput::validate(Request::create('/', 'POST', [...routePlanPayload(), $field => 'untrusted'])))
        ->toThrow(ValidationException::class);
})->with(['zone_id', 'vehicle_id', 'driver_agreement_id', 'status', 'planned_dist_km', 'payable_dist_km', 'optimization_status', 'estimated_duration_min']);

test('route planning rejects anonymous and other roles before database mutation', function (?string $role) {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/', 'POST', routePlanPayload());
    $user = $role === null ? null : User::factory()->make(['role' => $role, 'email_verified_at' => null, 'password_set_at' => null]);
    $request->setUserResolver(fn () => $user);
    try {
        app(SupervisorRoutePlanning::class)->create($request);
        $this->fail('Expected forbidden response.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([null, 'admin', 'manager', 'outside_worker', 'delivery_staff']);

test('route planning accepts only the calculated delivery date', function (string $date, bool $accepted) {
    $period = ['start' => '2026-12-28', 'end' => '2027-01-04'];
    if (! $accepted) {
        expect(fn () => RoutePlanInput::deliveryDate($date, $period))->toThrow(ValidationException::class);
    } else {
        RoutePlanInput::deliveryDate($date, $period);
        expect(true)->toBeTrue();
    }
})->with([['2026-12-28', true], ['2026-12-21', false], ['2027-01-04', false], ['2026-12-29', false]]);
