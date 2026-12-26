<?php

namespace App\Manufacturing;

use App\Models\Stock;
use Illuminate\Support\Facades\DB;

final class NetManufacturingLifecycle
{
    /**
     * Caller holds the parent Stock and item locks. Never reclassify terminal items.
     *
     * @param  list<string>  $ids
     */
    public function accept(Stock $stock, string $worker, array $ids, string $handover, string $at): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Manufacturing acceptance requires the verified receipt transaction.');
        }
        if ($stock->outside_worker_id !== $worker || $ids === []) {
            return;
        }
        $items = DB::table('iomdms.stock_items')->where('stock_id', $stock->getKey())->whereIn('item_id', $ids)
            ->where('status', 'planned')->where('progress_percent', 0)->get(['item_id']);
        foreach ($items as $item) {
            DB::table('iomdms.stock_items')->where('item_id', $item->item_id)->update(['status' => 'in_progress']);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $worker, 'entity_type' => 'stock_item', 'entity_id' => $item->item_id,
                'action' => 'worker_manufacturing_started', 'timestamp' => $at,
                'old_values' => json_encode(['status' => 'planned', 'progress_percent' => 0], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['status' => 'in_progress', 'progress_percent' => 0, 'receiver_handover_id' => $handover], JSON_THROW_ON_ERROR)]);
        }
        $this->refreshStock($stock);
    }

    /** A terminal unfinished NET never counts as fully manufactured. */
    public function refreshStock(Stock $stock): void
    {
        if ($stock->status->value === 'cancelled') {
            return;
        }
        $summary = DB::table('iomdms.stock_items')->where('stock_id', $stock->getKey())
            ->selectRaw("count(*) as allocated, count(*) FILTER (WHERE status <> 'planned') as started, count(*) FILTER (WHERE status IN ('completed','verified')) as manufactured")->firstOrFail();
        if ((int) $summary->allocated !== (int) $stock->planned_quantity) {
            return;
        }
        $state = (int) $summary->manufactured === (int) $summary->allocated ? 'completed' : ((int) $summary->started > 0 ? 'in_progress' : 'nets_assigned');
        DB::table('iomdms.stocks')->where('stock_id', $stock->getKey())->update(['status' => $state]);
    }
}
