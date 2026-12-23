<?php

namespace App\Manufacturing;

use Illuminate\Support\Collection;
use stdClass;

final class DeliveryStockUsage
{
    /**
     * @param  Collection<int, stdClass>  $stocks
     * @param  Collection<string, Collection<int, stdClass>>  $items
     * @param  Collection<int, stdClass>  $requests
     * @return array{usage: array<string, int>, used: int, maximum: ?int, blocked: ?string}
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
        if ($requests->contains('request_type', 'unavailable')) {
            $blocked = 'This Worker is unavailable for this delivery week.';
        }
        $maximum = $requests->where('request_type', 'quantity_change')->min('requested_qty');

        return ['usage' => $usage, 'used' => array_sum($usage), 'maximum' => $maximum === null ? null : (int) $maximum, 'blocked' => $blocked];
    }
}
