<?php

use App\Manufacturing\GenerateStockItems;
use App\Models\NetType;
use App\Models\Stock;
use App\Models\User;
use App\StockStatus;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function stockItemFixture(int $quantity = 3): array
{
    $createStaff = function (UserRole $role): User {
        $account = User::factory()->create(['role' => $role]);
        DB::table('iomdms.company_staff')->insert(['user_id' => $account->user_id, 'employee_code' => 'I-'.Str::uuid(), 'onboarding_status' => 'completed', 'onboarding_completed_at' => now()]);

        return $account;
    };

    $manager = $createStaff(UserRole::Manager);
    $supervisor = $createStaff(UserRole::Supervisor);
    $worker = $createStaff(UserRole::Worker);
    DB::table('iomdms.managers')->insert(['user_id' => $manager->user_id]);
    DB::table('iomdms.supervisors')->insert(['user_id' => $supervisor->user_id]);
    $zone = DB::table('iomdms.zones')->insertGetId(['zone_name' => 'Item Fixture Zone', 'delivery_day' => 2], 'zone_id');
    DB::table('iomdms.outside_workers')->insert(['user_id' => $worker->user_id, 'zone_id' => $zone, 'address' => 'Synthetic fixture']);
    $assignment = DB::table('iomdms.supervisor_zone_assignments')->insertGetId([
        'manager_id' => $manager->user_id, 'supervisor_id' => $supervisor->user_id,
        'zone_id' => $zone, 'effective_from' => '2026-11-30', 'effective_to' => '2099-12-31', 'status' => 'active',
    ], 'assignment_id');
    $stock = new Stock(['outside_worker_id' => $worker->user_id, 'week_start_date' => '2026-12-07', 'planned_quantity' => $quantity]);
    $stock->status = StockStatus::Planned;
    $stock->save();
    $net = NetType::query()->create(['type_name' => 'Item fixture '.Str::uuid(), 'unit_mfg_price' => '120.50']);

    stockItemQualify($worker->user_id, $net->getKey());

    return compact('manager', 'supervisor', 'worker', 'zone', 'assignment', 'stock', 'net');
}

function stockItemExpected(Stock $stock): array
{
    return [
        'outside_worker_id' => $stock->outside_worker_id,
        'week_start_date' => $stock->getRawOriginal('week_start_date'),
        'planned_quantity' => $stock->getRawOriginal('planned_quantity'),
    ];
}

function stockItemRow(array $fixture, string $number): array
{
    return [
        'stock_id' => $fixture['stock']->getKey(), 'net_type_id' => $fixture['net']->getKey(),
        'unique_net_no' => $number, 'applied_unit_price' => '31.25',
    ];
}

function stockItemGenerate(array $fixture, ?array $lines = null, ?array $expected = null): void
{
    $lines ??= [['net_type_id' => $fixture['net']->getKey(), 'quantity' => 3]];
    app(GenerateStockItems::class)->generate(
        $fixture['supervisor'], $fixture['stock']->getKey(), $expected ?? stockItemExpected($fixture['stock']),
        $lines, stockItemExpectedRates($lines),
    );
}

function stockItemExpectedRates(array $lines): array
{
    $rates = [];
    foreach ($lines as $line) {
        $id = $line['net_type_id'] ?? null;
        if (is_string($id) && Str::isUuid($id)) {
            $rates[strtolower($id)] = NetType::query()->find(strtolower($id))?->unit_mfg_price ?? '0.00';
        }
    }

    return $rates;
}

function stockItemQualify(string $workerId, string $netTypeId, int $capacity = Stock::MAX_PLANNED_QUANTITY): void
{
    DB::table('iomdms.worker_qualifications')->insert([
        'outside_worker_id' => $workerId, 'net_type_id' => $netTypeId, 'weekly_capacity' => $capacity,
    ]);
}
