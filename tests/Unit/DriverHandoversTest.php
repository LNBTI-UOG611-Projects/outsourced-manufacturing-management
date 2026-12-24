<?php

use App\Distribution\DriverHandovers;
use App\Distribution\DriverHandoverWeeks;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

test('Driver delivery weeks follow each zone and Sri Lanka midnight boundaries', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 18:45:00', 'UTC'));
    try {
        $data = app(DriverHandoverWeeks::class)->resolve(Request::create('/'), [
            (object) ['delivery_day' => 1, 'schedule_date' => '2026-12-28'],
            (object) ['delivery_day' => 2, 'schedule_date' => '2026-12-22'],
        ]);
        expect($data['periods'][1]['current'])->toBe(['start' => '2026-12-21', 'end' => '2026-12-28'])
            ->and($data['periods'][1]['upcoming'])->toBe(['start' => '2026-12-28', 'end' => '2027-01-04'])
            ->and($data['periods'][2]['current'])->toBe(['start' => '2026-12-15', 'end' => '2026-12-22'])
            ->and($data['filters']['week'])->toBe('all');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('historical delivery weeks are selectable and combine direction search and period filters', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'Asia/Colombo'));
    $data = app(DriverHandoverWeeks::class)->resolve(Request::create('/', 'GET', [
        'week' => 'previous', 'week_start' => '2026-12-14', 'direction' => 'deliver', 'search' => '  NET-000042  ',
    ]), [(object) ['delivery_day' => 1, 'schedule_date' => '2026-12-07'],
        (object) ['delivery_day' => 1, 'schedule_date' => '2026-12-14'], (object) ['delivery_day' => 1, 'schedule_date' => '2026-12-28']]);
    expect(array_column($data['previousWeeks'], 'start'))->toBe(['2026-12-14', '2026-12-07'])
        ->and($data['filters'])->toMatchArray(['direction' => 'deliver', 'week' => 'previous', 'week_start' => '2026-12-14', 'search' => 'NET-000042']);
});

test('invalid Driver handover filters and fabricated historical weeks are rejected', function (array $query) {
    expect(fn () => app(DriverHandoverWeeks::class)->resolve(Request::create('/', 'GET', $query), []))->toThrow(ValidationException::class);
})->with([[['direction' => 'accept_all']], [['week' => 'bad']], [['week' => 'previous', 'week_start' => '2020-01-01']],
    [['assignment' => 'not-an-id']], [['page' => 0]], [['search' => str_repeat('x', 181)]]]);

test('anonymous and other roles cannot load Driver Handovers even before opening a database snapshot', function (?string $role) {
    DB::shouldReceive('transaction')->never();
    $request = Request::create('/driver/stock-route');
    $request->setUserResolver(fn () => $role === null ? null : (new User)->forceFill(['role' => $role]));
    try {
        app(DriverHandovers::class)->index($request);
        $this->fail('Expected HTTP 403.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
})->with([null, 'admin', 'manager', 'supervisor', 'outside_worker']);

test('Driver stock query scopes every card to their own approved non-cancelled assignments without executing SQL', function () {
    $connection = new PostgresConnection(fn () => throw new RuntimeException('No database connections permitted.'), 'fixture');
    $query = $connection->query()->from('iomdms.route_assignments as a');
    DriverHandovers::scopeToDriver($query, 'driver-one');
    expect($query->toSql())->toContain('"a"."delivery_staff_id" = ?', '"r"."status" = ?', '"a"."status" <> ?')
        ->and($query->getBindings())->toBe(['driver-one', 'approved', 'cancelled']);
});

test('only receiver-confirmed NETs count as verified received', function (array $headerChanges, array $lineChanges, bool $expected) {
    $header = (object) array_replace(['protocol_version' => 1, 'type' => 'company_to_driver', 'to_user_id' => 'driver-one',
        'status' => 'partial', 'receiver_confirmed_by' => 'driver-one', 'receiver_confirmed_at' => '2026-12-23 10:00:00+05:30'], $headerChanges);
    $line = (object) array_replace(['verification_required' => true, 'outcome' => 'transferred', 'missing' => false,
        'verified_by' => 'driver-one', 'verified_at' => '2026-12-23 10:00:00+05:30'], $lineChanges);
    expect(DriverHandovers::verifiedLine($header, $line, 'driver-one'))->toBe($expected);
})->with([
    'confirmed partial' => [[], [], true],
    'confirmed full' => [['status' => 'completed'], [], true],
    'pending sender offer' => [['status' => 'pending', 'receiver_confirmed_at' => null], [], false],
    'legacy sender-only transfer' => [['protocol_version' => 0], [], false],
    'different receiver' => [['receiver_confirmed_by' => 'driver-two'], [], false],
    'different recipient' => [['to_user_id' => 'driver-two'], [], false],
    'Worker offer is not Driver receipt' => [['type' => 'driver_to_worker'], [], false],
    'missing NET stays with Company' => [[], ['outcome' => 'not_transferred', 'missing' => true], false],
    'unverified NET' => [[], ['verified_at' => null], false],
    'different line verifier' => [[], ['verified_by' => 'driver-two'], false],
    'pending line' => [[], ['outcome' => 'pending'], false],
    'unconfirmed protocol line' => [[], ['verification_required' => false], false],
]);

test('approved route choices follow zone delivery weeks and preserve a valid selected route', function (string $week, ?string $start, array $expected) {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'Asia/Colombo'));
    $routes = [
        (object) ['assign_id' => '11111111-1111-4111-8111-111111111111', 'delivery_day' => 1, 'schedule_date' => '2026-12-21', 'route_name' => 'Colombo', 'vehicle_number' => 'AB-1234'],
        (object) ['assign_id' => '22222222-2222-4222-8222-222222222222', 'delivery_day' => 1, 'schedule_date' => '2026-12-28', 'route_name' => 'Colombo', 'vehicle_number' => 'AB-1234'],
        (object) ['assign_id' => '33333333-3333-4333-8333-333333333333', 'delivery_day' => 2, 'schedule_date' => '2026-12-22', 'route_name' => 'Gampaha', 'vehicle_number' => 'CD-5678'],
        (object) ['assign_id' => '44444444-4444-4444-8444-444444444444', 'delivery_day' => 1, 'schedule_date' => '2026-12-14', 'route_name' => 'Colombo', 'vehicle_number' => 'AB-1234'],
    ];
    $service = app(DriverHandoverWeeks::class);
    $selection = $service->resolve(Request::create('/', 'GET', ['week' => $week, 'week_start' => $start, 'assignment' => $routes[$expected[0]]->assign_id, 'search' => 'NET-000042']), $routes);
    $result = $service->withRoutes($selection, $routes);
    expect(array_column($result['routes'], 'assign_id'))->toBe(array_map(fn ($i) => $routes[$i]->assign_id, $expected))
        ->and($result['filters']['assignment'])->toBe($routes[$expected[0]]->assign_id)
        ->and($result['filters']['search'])->toBe('NET-000042')
        ->and($result['routes'][0]['vehicle_number'])->toBe($routes[$expected[0]]->vehicle_number);
})->with([
    ['current', null, [0, 2]], ['upcoming', null, [1]], ['previous', '2026-12-14', [3]], ['all', null, [0, 1, 2, 3]],
]);

test('a route unavailable in the selected week resets to All Routes without affecting search', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'Asia/Colombo'));
    $routes = [(object) ['assign_id' => '11111111-1111-4111-8111-111111111111', 'delivery_day' => 1, 'schedule_date' => '2026-12-28']];
    $service = app(DriverHandoverWeeks::class);
    $selection = $service->resolve(Request::create('/', 'GET', ['week' => 'current', 'assignment' => $routes[0]->assign_id, 'search' => 'Anusha']), $routes);
    $result = $service->withRoutes($selection, $routes);
    expect($result['routes'])->toBe([])->and($result['filters']['assignment'])->toBe('')->and($result['filters']['search'])->toBe('Anusha');
});

test('unavailable assignment identifiers never become route options and empty previous weeks stay empty', function () {
    $service = app(DriverHandoverWeeks::class);
    $selection = $service->resolve(Request::create('/', 'GET', ['week' => 'previous', 'assignment' => '99999999-9999-4999-8999-999999999999']), []);
    $result = $service->withRoutes($selection, []);
    expect($result['routes'])->toBe([])->and($result['previousWeeks'])->toBe([])->and($result['filters']['assignment'])->toBe('');
});
