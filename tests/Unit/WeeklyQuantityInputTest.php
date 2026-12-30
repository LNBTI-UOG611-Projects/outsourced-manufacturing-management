<?php

use App\Manufacturing\DeliveryStockPlanning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

function quantityInputPayload(): array
{
    return ['confirmed' => true, 'expected_week_start_date' => '2026-12-28', 'workers' => [
        ['outside_worker_id' => '018ddd00-0000-7000-8000-000000000001', 'net_type_id' => '018ddd00-0000-7000-8000-000000000010', 'planned_quantity' => 10, 'stock_id' => null],
        ['outside_worker_id' => '018ddd00-0000-7000-8000-000000000002', 'net_type_id' => '018ddd00-0000-7000-8000-000000000010', 'planned_quantity' => 12, 'stock_id' => null],
    ]];
}

test('quantity finalization accepts multiple new stocks through one transactional boundary', function () {
    config(['business_clock.enabled' => false]);
    DB::shouldReceive('transaction')->once()->andThrow(new RuntimeException('Validated transaction boundary'));
    $request = Request::create('/', 'POST', quantityInputPayload());
    expect(fn () => app(DeliveryStockPlanning::class)->finalizeQuantities($request))->toThrow(RuntimeException::class, 'Validated transaction boundary');
});

test('invalid quantity finalization input cannot reach a database transaction', function (string $change) {
    config(['business_clock.enabled' => false]);
    DB::shouldReceive('transaction')->never();
    $payload = quantityInputPayload();
    match ($change) {
        'confirmation' => $payload['confirmed'] = false,
        'missing' => $payload['workers'] = [],
        'duplicate' => $payload['workers'][1] = $payload['workers'][0],
        'zero' => $payload['workers'][0]['planned_quantity'] = 0,
        'fraction' => $payload['workers'][0]['planned_quantity'] = 2.5,
        'net' => $payload['workers'][0]['net_type_id'] = '',
        'unexpected' => $payload['workers'][0]['status'] = 'nets_assigned',
        'date' => $payload['expected_week_start_date'] = 'not-a-date',
    };
    $request = Request::create('/', 'POST', $payload);
    expect(fn () => app(DeliveryStockPlanning::class)->finalizeQuantities($request))->toThrow(ValidationException::class);
})->with(['confirmation', 'missing', 'duplicate', 'zero', 'fraction', 'net', 'unexpected', 'date']);
