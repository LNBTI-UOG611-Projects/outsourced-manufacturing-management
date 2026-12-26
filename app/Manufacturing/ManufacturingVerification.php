<?php

namespace App\Manufacturing;

use App\BusinessClock;
use App\Models\Stock;
use App\Models\StockItem;
use App\StockItemStatus;
use App\StockStatus;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

final class ManufacturingVerification
{
    public function __construct(
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
    ) {}

    public function verify(string $actor, string $itemId): bool
    {
        return $this->write($actor, $itemId, function (Stock $stock, StockItem $item, CarbonImmutable $now) use ($actor, $itemId): bool {
            if ($item->status === StockItemStatus::Verified) {
                return false;
            }
            $context = (object) [
                'item_id' => $itemId, 'stock_id' => $stock->getKey(), 'outside_worker_id' => $stock->outside_worker_id,
                'completed_at' => $item->getRawOriginal('completed_at'),
            ];
            $evidence = $this->custody->evidence([$context])[$itemId];
            $hasOpen = DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $itemId)->where('status', 'open')->exists();
            $reason = $this->verificationBlock($item->getAttributes(), $evidence, $hasOpen, $now);
            if ($reason === null && ! $this->parentAllowsVerification($stock->getKey(), (int) $stock->getRawOriginal('planned_quantity'), $stock->status->value)) {
                $reason = 'The parent Stock needs review before verification.';
            }
            if ($reason !== null) {
                throw ValidationException::withMessages(['verification' => $reason]);
            }

            DB::table('iomdms.stock_items')->where('item_id', $itemId)->update([
                'status' => 'verified', 'verified_at' => $now->toIso8601String(), 'verified_by' => $actor,
            ]);
            $this->audit($actor, 'stock_item_verified', 'stock_item', $itemId, $now, ['status' => 'completed'], [
                'status' => 'verified', 'verified_by' => $actor, 'verified_at' => $now->toIso8601String(),
                'completed_at' => $context->completed_at, 'collected_at' => $evidence['collectedAt'], 'returned_at' => $evidence['returnedAt'],
            ]);

            return true;
        });
    }

    public function parentAllowsVerification(string $stockId, int $planned, string $status): bool
    {
        if (! in_array($status, ['in_progress', 'completed'], true)) {
            return false;
        }
        $items = DB::table('iomdms.stock_items')->where('stock_id', $stockId)
            ->selectRaw("count(*) AS allocated, count(*) FILTER (WHERE status IN ('completed', 'verified')) AS manufactured")
            ->firstOrFail();

        return ((int) $items->allocated === $planned)
            && (($status === 'completed') === ((int) $items->manufactured === $planned));
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $evidence
     */
    public function verificationBlock(array $item, array $evidence, bool $hasOpen, CarbonImmutable $now): ?string
    {
        if ($item['status'] === 'verified') {
            return 'This net has already been verified.';
        }
        if ($item['status'] !== 'completed' || (int) $item['progress_percent'] !== 100 || $item['completed_at'] === null
            || CarbonImmutable::parse($item['completed_at'])->greaterThan($now)) {
            return 'The net must have a valid manufacturing completion before verification.';
        }
        if ($item['verified_at'] !== null || $item['verified_by'] !== null || $item['monthly_earning_id'] !== null) {
            return 'The existing verification or earnings record needs review.';
        }
        if ($evidence['state'] !== 'returned_to_company' || ($evidence['holderKind'] ?? null) !== 'company'
            || ($evidence['hasUnscopedTransfer'] ?? true) || ! $evidence['qualifiedReceipt'] || $evidence['returnedAt'] === null
            || CarbonImmutable::parse($evidence['returnedAt'])->greaterThan($now)) {
            return 'Awaiting Driver collection and confirmed Company return. Worker completion alone is not eligible for Supervisor verification.';
        }
        if (! ($evidence['collectionConfirmed'] ?? false) || ! ($evidence['companyReceiptConfirmed'] ?? false)) {
            return 'Verification requires independent Driver confirmation of collection and authorized Company receiver confirmation of return.';
        }

        return $hasOpen ? 'Resolve all open discrepancies before verifying this net.' : null;
    }

    public function report(string $actor, string $itemId, string $submissionId, string $category, string $description): bool
    {
        if (! in_array($category, ManufacturingDiscrepancyCategory::activeValues(), true)) {
            throw ValidationException::withMessages(['category' => 'Choose missing item or manufacturing defect for a new report.']);
        }

        return $this->write($actor, $itemId, function (Stock $stock, StockItem $item, CarbonImmutable $now) use ($actor, $itemId, $submissionId, $category, $description): bool {
            $records = DB::table('iomdms.stock_item_discrepancies');
            $values = [
                'discrepancy_id' => $submissionId, 'stock_item_id' => $itemId, 'reported_by' => $actor,
                'category' => $category, 'description' => NetDiscrepancies::description($description), 'report_source' => 'supervisor_report', 'status' => 'open', 'reported_at' => $now->toIso8601String(),
            ];
            $previous = (clone $records)->where('discrepancy_id', $submissionId)->first();
            if ($previous !== null) {
                return $this->checkRetry($previous, $values);
            }
            if ($item->status === StockItemStatus::Verified) {
                throw ValidationException::withMessages(['discrepancy' => 'A verified net cannot receive a new discrepancy in this workflow.']);
            }
            if ($records->insertOrIgnore($values) === 0) {
                return $this->checkRetry($records->where('discrepancy_id', $submissionId)->firstOrFail(), $values);
            }
            $this->audit($actor, 'stock_item_discrepancy_reported', 'stock_item_discrepancy', $submissionId, $now, [], $values);

            return true;
        });
    }

    public function resolve(string $actor, string $itemId, string $discrepancyId, string $note, string $outcome = 'resolved_without_change'): bool
    {
        return $this->write($actor, $itemId, fn (Stock $stock, StockItem $item, CarbonImmutable $now): bool => app(NetDiscrepancies::class)->resolve($actor, $stock, $item, $discrepancyId, $note, $outcome));
    }

    /** @param Closure(Stock, StockItem, CarbonImmutable): bool $operation */
    private function write(string $actor, string $itemId, Closure $operation): bool
    {
        app(BusinessClock::class)->assertWritable();

        return DB::transaction(function (Connection $db) use ($actor, $itemId, $operation): bool {
            if ($db->transactionLevel() === 1) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } elseif ($db->scalar('SHOW transaction_isolation') !== 'read committed') {
                throw new LogicException('Manufacturing verification requires Read Committed isolation.');
            }
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);

            $stock = Stock::query()->whereIn('stock_id', StockItem::query()->whereKey($itemId)->select('stock_id'))
                ->lockForUpdate()->firstOrFail();
            $today = app(BusinessClock::class)->today();
            $zone = $this->workforce->lockCurrentZoneId($actor, $today);
            abort_unless($zone !== null, 403);
            $workerZone = $this->workforce->lockAllocationWorker($stock->outside_worker_id);
            abort_unless($this->workforce->activeAllocationSupervisor($actor, lock: true), 403);
            abort_unless($workerZone === $zone, 404);
            $item = $stock->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($stock->status === StockStatus::Cancelled) {
                throw ValidationException::withMessages(['verification' => 'A cancelled Stock cannot be changed.']);
            }

            return $operation($stock, $item, CarbonImmutable::now());
        }, 3);
    }

    /** @param array<string, string> $values */
    private function checkRetry(stdClass $prior, array $values): bool
    {
        foreach (['stock_item_id', 'reported_by', 'category', 'description'] as $field) {
            if ($prior->{$field} !== $values[$field]) {
                throw ValidationException::withMessages(['discrepancy' => 'This submission was already used. Refresh before reporting a new discrepancy.']);
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(string $actor, string $action, string $type, string $id, CarbonImmutable $now, array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor, 'action' => $action, 'entity_type' => $type, 'entity_id' => $id,
            'timestamp' => $now->toIso8601String(), 'old_values' => json_encode($before, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }
}
