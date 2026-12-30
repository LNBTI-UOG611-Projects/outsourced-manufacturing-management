<?php

use App\Distribution\UpcomingRouteStops;
use Carbon\CarbonImmutable;

function routeStopStock(string $id, string $worker, string $week, string $status = 'planned', int $quantity = 3): stdClass
{
    return (object) ['stock_id' => $id, 'outside_worker_id' => $worker, 'week_start_date' => $week,
        'net_type_id' => 'net-a', 'planned_quantity' => $quantity, 'status' => $status,
        'name' => $worker, 'employee_code' => $worker === 'Rupawathi' ? 'OW000005' : 'OW000003', 'type_name' => 'No 7001'];
}

function routeStopItem(string $id, string $stock, string $worker, string $type = 'Bonding Small'): stdClass
{
    return (object) ['item_id' => $id, 'stock_id' => $stock, 'outside_worker_id' => $worker,
        'net_type_id' => 'net-a', 'type_name' => $type, 'status' => 'in_progress',
        'progress_percent' => 30, 'completed_at' => null, 'verified_at' => null,
        'verified_by' => null, 'monthly_earning_id' => null];
}

/** @return array<string, mixed> */
function routeStopCustody(string $worker, bool $heldByWorker = true, bool $delivered = true): array
{
    return ['state' => $heldByWorker ? 'with_worker' : 'with_driver', 'hasUnscopedTransfer' => false,
        'latestTransferAt' => null, 'holderKind' => $heldByWorker ? 'worker' : 'driver',
        'holder' => $heldByWorker ? $worker : 'driver',
        'deliveredAt' => $delivered ? '2026-12-29T09:00:00+05:30' : null];
}

test('one Worker stop combines planned delivery with previous-week NETs still held by the Worker', function () {
    $stocks = collect([routeStopStock('upcoming', 'Kusum Renuka', '2027-01-04', quantity: 4),
        routeStopStock('previous', 'Kusum Renuka', '2026-12-28', 'in_progress', 2)]);
    $items = collect([routeStopItem('net-1', 'previous', 'Kusum Renuka'), routeStopItem('net-2', 'previous', 'Kusum Renuka')]);

    $stops = UpcomingRouteStops::summarize($stocks, $items, [
        'net-1' => routeStopCustody('Kusum Renuka'), 'net-2' => routeStopCustody('Kusum Renuka'),
    ], '2027-01-04', CarbonImmutable::parse('2027-01-03 12:00:00'));

    expect($stops)->toHaveCount(1)
        ->and($stops[0]['handing_over'])->toBe([['type_name' => 'No 7001', 'quantity' => 4]])
        ->and($stops[0]['collecting'])->toBe([['type_name' => 'Bonding Small', 'quantity' => 2]]);
});

test('planned stock without previous-week collectible NETs shows delivery only', function () {
    $stocks = collect([routeStopStock('upcoming', 'Kusum Renuka', '2027-01-04')]);

    $stops = UpcomingRouteStops::summarize($stocks, collect(), [], '2027-01-04', CarbonImmutable::parse('2027-01-03'));

    expect($stops)->toHaveCount(1)->and($stops[0]['handing_over'][0]['quantity'])->toBe(3)
        ->and($stops[0]['collecting'])->toBe([]);
});

test('previous-week collection remains visible without any upcoming stock assignment', function () {
    $stocks = collect([routeStopStock('previous', 'Rupawathi', '2026-12-28', 'in_progress', 1)]);
    $items = collect([routeStopItem('net-1', 'previous', 'Rupawathi')]);

    $stops = UpcomingRouteStops::summarize($stocks, $items, ['net-1' => routeStopCustody('Rupawathi')],
        '2027-01-04', CarbonImmutable::parse('2027-01-03'));

    expect($stops)->toHaveCount(1)->and($stops[0]['handing_over'])->toBe([])
        ->and($stops[0]['collecting'][0]['quantity'])->toBe(1);
});

test('partially fulfilled delivery and collection count only NETs still outstanding', function () {
    $stocks = collect([routeStopStock('upcoming', 'Kusum Renuka', '2027-01-04', 'nets_assigned', 2),
        routeStopStock('previous', 'Kusum Renuka', '2026-12-28', 'in_progress', 2)]);
    $items = collect([routeStopItem('new-1', 'upcoming', 'Kusum Renuka', 'No 7001'),
        routeStopItem('new-2', 'upcoming', 'Kusum Renuka', 'No 7001'),
        routeStopItem('old-1', 'previous', 'Kusum Renuka'), routeStopItem('old-2', 'previous', 'Kusum Renuka')]);

    $stops = UpcomingRouteStops::summarize($stocks, $items, [
        'new-1' => routeStopCustody('Kusum Renuka', false, false),
        'new-2' => routeStopCustody('Kusum Renuka'),
        'old-1' => routeStopCustody('Kusum Renuka'),
        'old-2' => routeStopCustody('Kusum Renuka', false),
    ], '2027-01-04', CarbonImmutable::parse('2027-01-03'));

    expect($stops)->toHaveCount(1)->and($stops[0]['handing_over'][0]['quantity'])->toBe(1)
        ->and($stops[0]['collecting'][0]['quantity'])->toBe(1);
});
