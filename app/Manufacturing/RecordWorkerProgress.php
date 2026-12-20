<?php

namespace App\Manufacturing;

use App\Models\Stock;
use App\Models\StockItem;
use App\StockItemStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class RecordWorkerProgress
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
    ) {}

    public function record(string $workerId, string $itemId, int $sections, int $expected): bool
    {
        if ($sections < 0 || $sections > 5 || $expected < 0 || $expected > 100) {
            throw ValidationException::withMessages(['sections' => 'Choose between zero and five completed sections.']);
        }

        return DB::transaction(function (Connection $db) use ($workerId, $itemId, $sections, $expected): bool {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } elseif ($db->scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new LogicException('Progress updates require Read Committed isolation.');
            }
            $stock = Stock::query()->where('outside_worker_id', $workerId)
                ->whereIn('stock_id', StockItem::query()->whereKey($itemId)->select('stock_id'))
                ->lockForUpdate()->firstOrFail();
            abort_unless($this->workforce->lockAllocationWorker($workerId) !== null
                && $this->workforce->activeVerifiedWorker($workerId, lock: true), 403);

            $item = $stock->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($stock->status === StockStatus::Cancelled || $item->status === StockItemStatus::Verified
                || ($stock->status === StockStatus::Completed && $item->status !== StockItemStatus::Completed)) {
                throw ValidationException::withMessages(['progress' => 'This net can no longer be updated.']);
            }
            $state = $this->custody->states($workerId, $stock->getKey(), [$itemId])[$itemId];
            if ($state !== 'with_worker') {
                throw ValidationException::withMessages(['delivery' => 'Progress requires confirmed delivery and current possession of this net.']);
            }

            $percent = $sections * 20;
            $saved = (int) $item->getRawOriginal('progress_percent');
            if ($percent === $saved) {
                return false;
            }
            if ($item->status === StockItemStatus::Completed || $percent < $saved || $expected !== $saved) {
                throw ValidationException::withMessages(['progress' => 'Progress has changed or cannot move backward. Refresh to see the saved progress.']);
            }
            $planned = (int) $stock->getRawOriginal('planned_quantity');
            if ($stock->items()->count() !== $planned) {
                throw ValidationException::withMessages(['progress' => 'The assigned item count needs review. Contact your Supervisor.']);
            }

            $before = $item->status->value;
            $parentBefore = $stock->status->value;
            $status = $percent === 100 ? StockItemStatus::Completed : StockItemStatus::InProgress;
            $now = CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
            $db->table('iomdms.stock_items')->where('item_id', $itemId)->update([
                'status' => $status->value,
                'progress_percent' => $percent,
                'completed_at' => $percent === 100 ? $now : null,
            ]);
            $unfinished = $stock->items()->whereIn('status', [StockItemStatus::Planned->value, StockItemStatus::InProgress->value])->exists();
            $parent = $unfinished ? StockStatus::InProgress : StockStatus::Completed;
            if ($stock->status !== $parent) {
                $stock->status = $parent;
                $stock->save();
            }

            $db->table('iomdms.audit_logs')->insert([
                'actor_user_id' => $workerId, 'action' => 'worker_manufacturing_progress',
                'entity_type' => 'stock_item', 'entity_id' => $itemId, 'timestamp' => $now,
                'old_values' => json_encode(['progress_percent' => $saved, 'status' => $before, 'stock_status' => $parentBefore], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['progress_percent' => $percent, 'status' => $status->value, 'stock_status' => $parent->value], JSON_THROW_ON_ERROR),
            ]);

            return true;
        }, 3);
    }
}
