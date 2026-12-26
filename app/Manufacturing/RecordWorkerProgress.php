<?php

namespace App\Manufacturing;

use App\BusinessClock;
use App\Distribution\ReceiverVerification;
use App\Models\Stock;
use App\Models\StockItem;
use App\StockItemStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

final class RecordWorkerProgress
{
    public const SECTION_KEYS = ['top', 'left', 'back', 'right', 'bottom'];

    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
    ) {}

    public function record(string $workerId, string $itemId, int $sections, int $expected): bool
    {
        if ($sections < 0 || $sections > 5 || $expected < 0 || $expected > 100) {
            throw ValidationException::withMessages(['sections' => 'Choose between zero and five completed sections.']);
        }

        return $this->recordPercent($workerId, $itemId, $sections * 20, $expected);
    }

    /** Legacy stage-count entry point; arbitrary percentages are never accepted. */
    public function recordPercent(string $workerId, string $itemId, int $percent, int $expected): bool
    {
        app(BusinessClock::class)->assertWritable();
        if ($percent < 0 || $percent > 100 || $percent % 20 !== 0 || $expected < 0 || $expected > 100) {
            throw ValidationException::withMessages(['progress' => 'Progress must be a completed stage: 0, 20, 40, 60, 80 or 100 percent.']);
        }

        return DB::transaction(function (Connection $db) use ($workerId, $itemId, $percent, $expected): bool {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } elseif ($db->scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new LogicException('Progress updates require Read Committed isolation.');
            }
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $stock = Stock::query()->where('outside_worker_id', $workerId)
                ->whereIn('stock_id', StockItem::query()->whereKey($itemId)->select('stock_id'))
                ->lockForUpdate()->firstOrFail();
            abort_unless($this->workforce->lockAllocationWorker($workerId) !== null
                && $this->workforce->activeVerifiedWorker($workerId, lock: true), 403);

            $item = $stock->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            ReceiverVerification::assertNotPending([$itemId]);
            if (Schema::hasTable('iomdms.stock_item_sections') && DB::table('iomdms.stock_item_sections')->where('stock_item_id', $itemId)->exists()) {
                throw ValidationException::withMessages(['progress' => 'Use My NETs to update the saved five-section progress.']);
            }
            if ($stock->status === StockStatus::Cancelled || ! in_array($item->status, [StockItemStatus::Planned, StockItemStatus::InProgress, StockItemStatus::Completed], true)
                || ($stock->status === StockStatus::Completed && $item->status !== StockItemStatus::Completed)) {
                throw ValidationException::withMessages(['progress' => 'This net can no longer be updated.']);
            }
            $state = $this->custody->states($workerId, $stock->getKey(), [$itemId])[$itemId];
            if ($state !== 'with_worker') {
                throw ValidationException::withMessages(['delivery' => 'Progress requires confirmed delivery and current possession of this net.']);
            }
            if (DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $itemId)->where('category', 'manufacturing_defect')->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['progress' => 'Manufacturing is paused until your Supervisor inspects and resolves the open defect.']);
            }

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
            $unfinished = $stock->items()->whereNotIn('status', [StockItemStatus::Completed->value, StockItemStatus::Verified->value])->exists();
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

    /**
     * Validate raw section values and calculate the sole persisted aggregate.
     *
     * @param  array<string, mixed>  $sections
     */
    public static function sectionOverall(array $sections): int
    {
        if (array_diff(array_keys($sections), self::SECTION_KEYS) !== [] || count($sections) !== 5) {
            throw ValidationException::withMessages(['sections' => 'Provide all five manufacturing sections.']);
        }
        $incomplete = false;
        $completed = 0;
        foreach (self::SECTION_KEYS as $key) {
            $value = $sections[$key];
            if (! is_int($value) || ! in_array($value, [0, 100], true)) {
                throw ValidationException::withMessages(['sections' => 'Each stage must be either not completed or completed.']);
            }
            if ($value === 100 && $incomplete) {
                throw ValidationException::withMessages(['sections' => 'Complete stages in order: Top, Left side, Back, Right side, Bottom.']);
            }
            $incomplete = $incomplete || $value === 0;
            $completed += $value === 100 ? 1 : 0;
        }

        return $completed * 20;
    }

    /** @param array<string, int> $sections */
    public function recordSections(string $worker, string $id, array $sections, int $revision, int $expected, string $submission, bool $confirmed): bool
    {
        app(BusinessClock::class)->assertWritable();
        $percent = self::sectionOverall($sections);
        $sections = array_replace(array_fill_keys(self::SECTION_KEYS, 0), $sections);
        if ($percent === 100 && ! $confirmed) {
            throw ValidationException::withMessages(['confirmed' => 'Confirm that all five sections are physically complete.']);
        }
        abort_unless(Schema::hasTable('iomdms.stock_item_sections'), 503, 'Manufacturing setup is pending.');

        return DB::transaction(function (Connection $db) use ($worker, $id, $sections, $revision, $expected, $submission, $percent): bool {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } elseif ($db->scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new LogicException('Section progress requires Read Committed isolation.');
            }
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $stock = Stock::query()->where('outside_worker_id', $worker)->whereIn('stock_id', StockItem::query()->whereKey($id)->select('stock_id'))->lockForUpdate()->firstOrFail();
            abort_unless($this->workforce->lockAllocationWorker($worker) !== null && $this->workforce->activeVerifiedWorker($worker, lock: true), 403);
            $item = $stock->items()->whereKey($id)->lockForUpdate()->firstOrFail();
            ReceiverVerification::assertNotPending([$id]);
            $context = (object) [...$item->getAttributes(), 'outside_worker_id' => $worker];
            $evidence = $this->custody->evidence([$context])[$id];
            $access = app(WorkerManufacturingAccess::class);
            if (! $access->received($evidence, $access->confirmations([$id], $worker)[$id] ?? [], $worker)) {
                throw ValidationException::withMessages(['custody' => 'Manufacturing requires your independently verified receipt and current possession of this NET.']);
            }
            $row = DB::table('iomdms.stock_item_sections')->where('stock_item_id', $id)->lockForUpdate()->first();
            $saved = [];
            foreach (self::SECTION_KEYS as $key) {
                $saved[$key] = $row === null ? 0 : (int) $row->{$key.'_percent'};
            }
            if ($row !== null && $row->last_submission_id === $submission) {
                abort_unless($saved === $sections && $row->updated_by === $worker, 409, 'This submission already has different saved results.');

                return false;
            }
            if ($stock->status === StockStatus::Cancelled || ! in_array($item->status, [StockItemStatus::Planned, StockItemStatus::InProgress], true)) {
                throw ValidationException::withMessages(['progress' => 'This NET is finalized and read-only.']);
            }
            if (DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $id)->where('category', 'manufacturing_defect')->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['progress' => 'Awaiting Supervisor Inspection.']);
            }
            if (($row === null ? 0 : (int) $row->revision) !== $revision || (int) $item->progress_percent !== $expected) {
                throw ValidationException::withMessages(['progress' => 'Progress changed in another session. Refresh before saving.']);
            }
            if ($row === null && $item->progress_percent > 0 && $percent !== 100) {
                throw ValidationException::withMessages(['sections' => 'Earlier progress has no recorded section breakdown. Supervisor review is required; you may confirm full completion when physically finished.']);
            }
            foreach (self::SECTION_KEYS as $key) {
                if ($sections[$key] < $saved[$key]) {
                    throw ValidationException::withMessages(['sections' => 'Saved section progress cannot move backward.']);
                }
            }
            if ($row !== null && $saved === $sections) {
                return false;
            }
            if ($stock->items()->count() !== (int) $stock->planned_quantity) {
                throw ValidationException::withMessages(['progress' => 'The assigned item count needs Supervisor review.']);
            }
            abort_if(DB::table('iomdms.stock_item_sections')->where('last_submission_id', $submission)->exists(), 409, 'This submission has already been used.');
            $at = CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
            $values = ['revision' => $revision + 1, 'last_submission_id' => $submission, 'updated_by' => $worker, 'updated_at' => $at];
            foreach (self::SECTION_KEYS as $key) {
                $values[$key.'_percent'] = $sections[$key];
            }
            if ($row === null) {
                DB::table('iomdms.stock_item_sections')->insert(['stock_item_id' => $id, ...$values]);
            } else {
                DB::table('iomdms.stock_item_sections')->where('stock_item_id', $id)->update($values);
            }
            $status = $percent === 100 ? 'completed' : 'in_progress';
            DB::table('iomdms.stock_items')->where('item_id', $id)->update(['progress_percent' => $percent, 'status' => $status, 'completed_at' => $percent === 100 ? $at : null]);
            app(NetManufacturingLifecycle::class)->refreshStock($stock);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $worker, 'entity_type' => 'stock_item', 'entity_id' => $id, 'action' => 'worker_section_progress', 'timestamp' => $at,
                'old_values' => json_encode(['sections' => $row === null ? null : $saved, 'progress_percent' => $expected, 'status' => $item->status->value, 'revision' => $revision], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['sections' => $sections, 'progress_percent' => $percent, 'status' => $status, 'revision' => $revision + 1, 'submission_id' => $submission, 'completed_at' => $percent === 100 ? $at : null], JSON_THROW_ON_ERROR)]);

            return true;
        }, 3);
    }
}
