<?php

use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/StockItemFixtures.php';

function workerManufacturingFixture(int $quantity = 2): array
{
    $fixture = stockItemFixture($quantity);
    DB::table('iomdms.outside_workers')->where('user_id', $fixture['worker']->getKey())->update(['latitude' => 7.15, 'longitude' => 80.05]);
    $fixture['items'] = [];
    for ($number = 0; $number < $quantity; $number++) {
        $fixture['items'][] = DB::table('iomdms.stock_items')->insertGetId(stockItemRow($fixture, 'WORKER-'.Str::uuid()), 'item_id');
    }

    return $fixture;
}

function workerManufacturingDelivery(
    array $fixture, array $outcomes, array $overrides = [], ?array $transport = null,
    string $time = '2026-12-07T07:30:00+05:30',
): array {
    if ($transport === null) {
        $driver = User::factory()->create(['role' => UserRole::Driver])->user_id;
        DB::table('iomdms.company_staff')->insert(['user_id' => $driver, 'employee_code' => 'D-'.Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
        DB::table('iomdms.delivery_staff')->insert(['user_id' => $driver, 'zone_id' => $fixture['zone']]);
        $vehicle = DB::table('iomdms.vehicles')->insertGetId(['number' => 'V-'.Str::uuid(), 'status' => 'available', 'owner_delivery_staff_id' => $driver], 'vehicle_id');
        $route = DB::table('iomdms.routes')->insertGetId(['zone_id' => $fixture['zone'], 'route_name' => 'Fixture delivery', 'status' => 'approved'], 'route_id');
        $stop = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $route, 'outside_worker_id' => $fixture['worker']->user_id, 'stop_sequence' => 1], 'stop_id');
        $assignment = DB::table('iomdms.route_assignments')->insertGetId([
            'route_id' => $route, 'delivery_staff_id' => $driver, 'vehicle_id' => $vehicle,
            'schedule_date' => '2026-12-07', 'status' => 'completed',
            'started_at' => '2026-12-07T07:00:00+05:30', 'finished_at' => '2026-12-07T09:00:00+05:30',
        ], 'assign_id');
        $visit = DB::table('iomdms.route_stop_visits')->insertGetId([
            'route_assignment_id' => $assignment, 'route_id' => $route, 'route_stop_id' => $stop, 'status' => 'completed',
            'arrived_at' => '2026-12-07T07:15:00+05:30', 'departed_at' => '2026-12-07T08:30:00+05:30',
        ], 'visit_id');
        $transport = compact('driver', 'vehicle', 'route', 'stop', 'assignment', 'visit');
    }
    $header = [
        'protocol_version' => 0,
        'stock_id' => $fixture['stock']->getKey(),
        'route_assignment_id' => $transport['assignment'], 'route_stop_visit_id' => $transport['visit'],
        'from_user_id' => $transport['driver'], 'to_user_id' => $fixture['worker']->user_id,
        'type' => 'driver_to_worker', 'handover_date' => $time, 'status' => 'completed', ...$overrides,
    ];
    $receiverVerified = (int) $header['protocol_version'] === 1;
    if ($receiverVerified) {
        $header += ['receiver_confirmed_by' => $header['to_user_id'], 'receiver_confirmed_at' => $header['handover_date']];
    }
    $handoverId = DB::table('iomdms.stock_handovers')->insertGetId($header, 'handover_id');
    foreach ($outcomes as $id => $outcome) {
        DB::table('iomdms.stock_handover_items')->insert(['handover_id' => $handoverId, 'stock_item_id' => $id, 'outcome' => $outcome,
            ...($receiverVerified ? ['verification_required' => true, 'verified_by' => $header['to_user_id'], 'verified_at' => $header['handover_date'], 'missing' => $outcome !== 'transferred'] : [])]);
    }

    return $transport;
}

function workerManufacturingHeader(array $fixture, string $week, bool $withItem = true): Stock
{
    $stock = new Stock(['outside_worker_id' => $fixture['worker']->user_id, 'week_start_date' => $week, 'planned_quantity' => 1]);
    $stock->status = StockStatus::Planned;
    $stock->save();
    if ($withItem) {
        DB::table('iomdms.stock_items')->insert(stockItemRow([...$fixture, 'stock' => $stock], 'HISTORY-'.Str::uuid()));
    }

    return $stock;
}
