<?php

namespace App\Distribution;

use App\Manufacturing\WorkerItemCustody;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class UpcomingRouteStops
{
    public function __construct(private readonly WorkerItemCustody $custody) {}

    /** @return list<array<string, mixed>> */
    public function forZone(string $zoneId, string $weekStart): array
    {
        $previousWeek = CarbonImmutable::parse($weekStart)->subWeek()->toDateString();
        $stocks = DB::table('iomdms.stocks as stock')
            ->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stock.outside_worker_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.net_types as net', 'net.net_type_id', '=', 'stock.net_type_id')
            ->where('worker.zone_id', $zoneId)
            ->whereIn('stock.week_start_date', [$previousWeek, $weekStart])
            ->where('stock.status', '<>', 'cancelled')
            ->orderBy('staff.employee_code')->orderBy('stock.stock_id')
            ->get(['stock.stock_id', 'stock.outside_worker_id', 'stock.week_start_date', 'stock.net_type_id', 'stock.planned_quantity', 'stock.status', 'account.name', 'staff.employee_code', 'net.type_name', 'worker.latitude', 'worker.longitude']);

        if ($stocks->isEmpty()) {
            return [];
        }

        $items = DB::table('iomdms.stock_items as item')
            ->join('iomdms.stocks as stock', 'stock.stock_id', '=', 'item.stock_id')
            ->leftJoin('iomdms.net_types as net', 'net.net_type_id', '=', 'item.net_type_id')
            ->whereIn('item.stock_id', $stocks->pluck('stock_id'))
            ->get(['item.*', 'stock.outside_worker_id', 'net.type_name']);

        return self::summarize($stocks, $items, $this->custody->evidence($items), $weekStart, CarbonImmutable::now());
    }

    /**
     * @param  Collection<int, stdClass>  $stocks
     * @param  Collection<int, stdClass>  $items
     * @param  array<string, array<string, mixed>>  $evidence
     * @return list<array<string, mixed>>
     */
    public static function summarize(Collection $stocks, Collection $items, array $evidence, string $weekStart, CarbonImmutable $now): array
    {
        $byStock = $items->groupBy('stock_id');
        $stops = [];
        foreach ($stocks as $stock) {
            $workerId = $stock->outside_worker_id;
            $stockItems = $byStock->get($stock->stock_id, collect());
            $handingOver = [];
            $collecting = [];

            if ($stock->week_start_date === $weekStart) {
                if ($stock->net_type_id !== null && $stock->type_name !== null && $stock->status === 'planned' && $stockItems->isEmpty()) {
                    $handingOver[$stock->net_type_id] = (int) $stock->planned_quantity;
                } elseif ($stock->net_type_id !== null && $stock->type_name !== null && $stockItems->count() === (int) $stock->planned_quantity
                    && $stockItems->every(fn (stdClass $item): bool => $item->net_type_id === $stock->net_type_id && isset($evidence[$item->item_id])
                        && $evidence[$item->item_id]['state'] !== 'needs_review' && ! $evidence[$item->item_id]['hasUnscopedTransfer'])) {
                    $handingOver[$stock->net_type_id] = $stockItems->filter(fn (stdClass $item): bool => $item->status !== 'cancelled'
                        && $evidence[$item->item_id]['deliveredAt'] === null)->count();
                }
            } else {
                foreach ($stockItems as $item) {
                    $state = $evidence[$item->item_id] ?? null;
                    if ($item->status !== 'cancelled' && $item->type_name !== null && $state !== null
                        && TransferEligibility::snapshot(TransferOperation::Collect, $item, $state, '', '', $now) !== null) {
                        $collecting[$item->net_type_id] = ($collecting[$item->net_type_id] ?? 0) + 1;
                    }
                }
            }

            if (array_sum($handingOver) === 0 && array_sum($collecting) === 0) {
                continue;
            }

            $stop = $stops[$workerId] ?? ['user_id' => $workerId, 'name' => $stock->name, 'employee_code' => $stock->employee_code,
                'latitude' => $stock->latitude ?? null, 'longitude' => $stock->longitude ?? null,
                'handing_over' => [], 'collecting' => []];
            foreach ($handingOver as $netTypeId => $quantity) {
                if ($quantity > 0) {
                    $stop['handing_over'][$netTypeId] = ['type_name' => $stock->type_name,
                        'quantity' => ($stop['handing_over'][$netTypeId]['quantity'] ?? 0) + $quantity];
                }
            }
            foreach ($collecting as $netTypeId => $quantity) {
                $typeName = $stockItems->firstWhere('net_type_id', $netTypeId)?->type_name;
                $stop['collecting'][$netTypeId] = ['type_name' => $typeName,
                    'quantity' => ($stop['collecting'][$netTypeId]['quantity'] ?? 0) + $quantity];
            }
            $stops[$workerId] = $stop;
        }

        $result = array_values(array_map(static fn (array $stop): array => [
            ...$stop,
            'handing_over' => array_values($stop['handing_over']),
            'collecting' => array_values($stop['collecting']),
            'net_count' => array_sum(array_column($stop['handing_over'], 'quantity')) + array_sum(array_column($stop['collecting'], 'quantity')),
        ], $stops));
        usort($result, static fn (array $first, array $second): int => strnatcasecmp($first['employee_code'], $second['employee_code']) ?: strcmp($first['user_id'], $second['user_id']));

        return $result;
    }
}
