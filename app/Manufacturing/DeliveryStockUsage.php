<?php

namespace App\Manufacturing;

use Illuminate\Support\Collection;
use stdClass;

final class DeliveryStockUsage
{
    /**
     * @param  array<int, int>  $remainingCapacities
     */
    public static function canPlanNewStock(bool $hasActiveStock, string $capacityPercent, ?string $blocked, array $remainingCapacities): bool
    {
        if ($hasActiveStock || $blocked !== null || CapacityPercentage::basisPoints($capacityPercent) === 0) {
            return false;
        }

        foreach ($remainingCapacities as $remaining) {
            if ($remaining > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, stdClass>  $stocks
     * @param  Collection<string, Collection<int, stdClass>>  $items
     * @param  Collection<int, stdClass>  $requests
     * @return array{usage: array<string, int>, used: int, maximum: ?int, capacity_percent: string, blocked: ?string}
     */
    public static function summarize(Collection $stocks, Collection $items, Collection $requests): array
    {
        $usage = [];
        $blocked = null;
        foreach ($stocks as $stock) {
            $children = $items->get($stock->stock_id) ?? collect();
            if ($stock->status === 'cancelled') {
                if ($children->isNotEmpty()) {
                    $blocked = 'Existing cancelled stock contains items and needs review.';
                }

                continue;
            }
            if ($stock->net_type_id !== null) {
                if ($children->isNotEmpty() && ($children->sum('quantity') !== (int) $stock->planned_quantity || $children->contains(fn ($item) => $item->net_type_id !== $stock->net_type_id))) {
                    $blocked = 'Existing stock items need review before further planning.';
                }
                $usage[$stock->net_type_id] = ($usage[$stock->net_type_id] ?? 0) + (int) $stock->planned_quantity;
            } elseif ($children->isEmpty()) {
                $blocked = 'An overlapping legacy draft needs a Net Type before more stock can be planned.';
            } else {
                foreach ($children as $item) {
                    $usage[$item->net_type_id] = ($usage[$item->net_type_id] ?? 0) + (int) $item->quantity;
                }
            }
        }
        if ($requests->groupBy('week_start_date')->contains(fn ($group) => $group->count() > 1)) {
            $blocked = 'Resolve conflicting approved availability decisions first.';
        }
        if ($requests->contains(fn ($request) => CapacityPercentage::basisPoints($request->requested_capacity_percent) === 0)) {
            $blocked = 'This Worker is unavailable for this delivery week.';
        }
        $percent = $requests->min('requested_capacity_percent') ?? '100.00';

        return ['usage' => $usage, 'used' => array_sum($usage), 'maximum' => null, 'capacity_percent' => (string) $percent, 'blocked' => $blocked];
    }
}
