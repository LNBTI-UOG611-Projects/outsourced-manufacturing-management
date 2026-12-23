<?php

use App\Models\User;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/WorkerManufacturingFixtures.php';
require_once __DIR__.'/ReceiverCustodyFixtures.php';

function routeDeliveryFixture(int $quantity = 3): array
{
    $f = workerManufacturingFixture($quantity);
    DB::table('iomdms.outside_workers')->where('user_id', $f['worker']->getKey())
        ->update(['latitude' => '7.150000', 'longitude' => '80.050000']);
    $driver = User::factory()->create(['role' => UserRole::Driver]);
    DB::table('iomdms.company_staff')->insert(['user_id' => $driver->user_id, 'employee_code' => 'D-'.Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);
    DB::table('iomdms.delivery_staff')->insert(['user_id' => $driver->user_id, 'zone_id' => $f['zone']]);
    $vehicle = DB::table('iomdms.vehicles')->insertGetId(['number' => (string) Str::uuid(), 'status' => 'available', 'owner_delivery_staff_id' => $driver->user_id], 'vehicle_id');
    $route = DB::table('iomdms.routes')->insertGetId(['zone_id' => $f['zone'], 'route_name' => 'Distribution route', 'status' => 'approved'], 'route_id');
    $stop = DB::table('iomdms.route_stops')->insertGetId(['route_id' => $route, 'outside_worker_id' => $f['worker']->user_id, 'stop_sequence' => 1], 'stop_id');
    $journey = DB::table('iomdms.route_assignments')->insertGetId([
        'route_id' => $route, 'delivery_staff_id' => $driver->user_id, 'vehicle_id' => $vehicle,
        'schedule_date' => '2026-12-07', 'status' => 'in_progress', 'started_at' => '2026-12-07T07:00:00+05:30',
    ], 'assign_id');

    return $f + compact('driver', 'vehicle', 'route', 'stop', 'journey');
}

function routeTransferPayload(array $f, array $lines, ?string $reason = null): array
{
    return ['confirmed' => true, 'submission_id' => (string) Str::uuid(), 'stock_id' => $f['stock']->getKey(),
        'items' => array_map(fn ($id, $outcome) => ['item_id' => $id, 'outcome' => $outcome], array_keys($lines), array_values($lines)),
        'reason' => $reason];
}
