<?php

namespace App\Manufacturing;

use App\BusinessClock;
use App\Distribution\ReceiverVerification;
use App\Models\Stock;
use App\Models\StockItem;
use App\StockItemStatus;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class NetDiscrepancies
{
    public static function description(string $value, string $field = 'description'): string
    {
        return Validator::make([$field => trim($value)], [$field => ['required', 'string', 'min:10', 'max:2000', 'regex:/\pL.*\pL/u']])->validate()[$field];
    }

    /**
     * Called inside the receiver confirmation transaction after the immutable outcome is finalized.
     *
     * @param  list<string>  $missing
     */
    public function receipt(stdClass $header, array $missing, string $description, string $at, string $source = 'receiver_confirmation'): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Receipt discrepancies require the receiver transaction.');
        }
        foreach ($missing as $id) {
            $existing = DB::table('iomdms.stock_item_discrepancies')->where('originating_handover_id', $header->handover_id)->where('stock_item_id', $id)->exists();
            if ($existing) {
                continue;
            }
            $discrepancy = (string) Str::uuid();
            DB::table('iomdms.stock_item_discrepancies')->insert([
                'discrepancy_id' => $discrepancy,
                'stock_item_id' => $id, 'reported_by' => $header->to_user_id, 'category' => 'missing_item', 'description' => $description,
                'status' => 'open', 'reported_at' => $at, 'recorded_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'),
                'originating_handover_id' => $header->handover_id, 'report_source' => $source,
            ]);
            $reconciled = $source === 'legacy_reconciliation';
            $this->audit($reconciled ? null : $header->to_user_id, $reconciled ? 'legacy_missing_net_reconciled' : 'stock_item_discrepancy_reported', $discrepancy, [
                'stock_item_id' => $id, 'originating_handover_id' => $header->handover_id, 'report_source' => $source,
                'reported_at' => $at, 'original_receiver_id' => $header->to_user_id, 'status' => 'open',
            ]);
        }
    }

    public function workerReport(Request $request, string $itemId, string $submission, string $description): bool
    {
        app(BusinessClock::class)->assertWritable();
        $description = self::description($description);

        return DB::transaction(function () use ($request, $itemId, $submission, $description): bool {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Worker, 403);
            $stock = Stock::query()->where('outside_worker_id', $actor->getKey())->whereIn('stock_id', StockItem::query()->whereKey($itemId)->select('stock_id'))->lockForUpdate()->firstOrFail();
            abort_unless(app(WeeklyStockWorkforce::class)->activeVerifiedWorker($actor->getKey(), lock: true), 403);
            $item = $stock->items()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            if (app(WorkerItemCustody::class)->states($actor->getKey(), $stock->getKey(), [$itemId])[$itemId] !== 'with_worker') {
                throw ValidationException::withMessages(['discrepancy' => 'Only a NET genuinely received and currently held by you can be reported.']);
            }
            $previous = DB::table('iomdms.stock_item_discrepancies')->where('discrepancy_id', $submission)->first();
            if ($previous !== null) {
                abort_unless($previous->stock_item_id === $itemId && $previous->reported_by === $actor->getKey() && $previous->category === 'manufacturing_defect' && $previous->description === $description, 409);

                return false;
            }
            if (! in_array($item->status, [StockItemStatus::Planned, StockItemStatus::InProgress], true) || $stock->status->value === 'cancelled'
                || DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $itemId)->where('category', 'manufacturing_defect')->where('status', 'open')->exists()) {
                throw ValidationException::withMessages(['discrepancy' => 'This NET is finalized or already has an open manufacturing defect report.']);
            }
            DB::table('iomdms.stock_item_discrepancies')->insert(['discrepancy_id' => $submission, 'stock_item_id' => $itemId, 'reported_by' => $actor->getKey(),
                'category' => 'manufacturing_defect', 'description' => $description, 'status' => 'open', 'reported_at' => CarbonImmutable::now()->toIso8601String(), 'report_source' => 'worker_report']);
            $this->audit($actor->getKey(), 'stock_item_discrepancy_reported', $submission, ['stock_item_id' => $itemId, 'category' => 'manufacturing_defect', 'report_source' => 'worker_report', 'status' => 'open']);

            return true;
        }, 3);
    }

    /** Caller holds authorized Supervisor, Stock and item locks. */
    public function resolve(string $actor, Stock $stock, StockItem $item, string $id, string $note, string $outcome): bool
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Inspection requires an authorized locked transaction.');
        }
        $workforce = app(WeeklyStockWorkforce::class);
        $zone = $workforce->lockCurrentZoneId($actor, app(BusinessClock::class)->today());
        abort_unless($zone !== null && $workforce->activeAllocationSupervisor($actor, lock: true), 403);
        abort_unless($workforce->lockAllocationWorker($stock->outside_worker_id) === $zone && $item->getRawOriginal('stock_id') === $stock->getKey(), 404);
        $note = self::description($note, 'resolution_note');
        $record = DB::table('iomdms.stock_item_discrepancies')->where('stock_item_id', $item->getKey())->where('discrepancy_id', $id)->lockForUpdate()->firstOrFail();
        if ($record->status === 'resolved') {
            if ($record->resolved_by === $actor && $record->resolution_note === $note && ($record->resolution_outcome ?? 'resolved_without_change') === $outcome) {
                return false;
            }
            throw ValidationException::withMessages(['resolution_note' => 'This discrepancy has already been resolved.']);
        }
        if ($outcome === 'investigating') {
            $this->audit($actor, 'stock_item_discrepancy_inspected', $id, ['resolution_outcome' => 'investigating', 'inspection_note' => $note, 'status' => 'open']);

            return true;
        }
        $valid = ['resolved_without_change', 'cancelled'];
        if ($record->category === 'manufacturing_defect') {
            $valid = ['resolved_without_change', 'usable', 'not_manufactured', 'cancelled'];
        }
        if (! in_array($outcome, $valid, true) || $item->status === StockItemStatus::Verified || $item->getRawOriginal('monthly_earning_id') !== null
            || CarbonImmutable::parse($record->reported_at)->isFuture()) {
            throw ValidationException::withMessages(['resolution_outcome' => 'Choose an allowed inspected decision for this discrepancy and NET.']);
        }
        if (in_array($outcome, ['not_manufactured', 'cancelled'], true) && in_array($item->status, [StockItemStatus::Cancelled, StockItemStatus::NotManufactured, StockItemStatus::PartiallyCompleted], true)) {
            throw ValidationException::withMessages(['resolution_outcome' => 'The NET manufacturing state is already finalized.']);
        }
        if ($outcome === 'not_manufactured' && ! in_array($item->status, [StockItemStatus::Planned, StockItemStatus::InProgress], true)) {
            throw ValidationException::withMessages(['resolution_outcome' => 'Only unfinished NETs may be inspected as not manufactured.']);
        }
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
        $changes = ['status' => 'resolved', 'resolved_by' => $actor, 'resolution_note' => $note, 'resolution_outcome' => $outcome, 'resolved_at' => $now];
        DB::table('iomdms.stock_item_discrepancies')->where('discrepancy_id', $id)->update($changes);
        if (in_array($outcome, ['not_manufactured', 'cancelled'], true)) {
            DB::table('iomdms.stock_items')->where('item_id', $item->getKey())->update(['status' => $outcome]);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor, 'action' => 'net_manufacturing_inspected', 'entity_type' => 'stock_item', 'entity_id' => $item->getKey(), 'timestamp' => $now,
                'old_values' => json_encode(['status' => $item->status->value, 'progress_percent' => $item->progress_percent], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['status' => $outcome, 'progress_percent' => $item->progress_percent, 'discrepancy_id' => $id], JSON_THROW_ON_ERROR)]);
            app(NetManufacturingLifecycle::class)->refreshStock($stock);
        }
        $this->audit($actor, 'stock_item_discrepancy_resolved', $id, $changes);

        return true;
    }

    /** @param array<string, mixed> $facts */
    private function audit(?string $actor, string $action, string $id, array $facts): void
    {
        DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor, 'action' => $action, 'entity_type' => 'stock_item_discrepancy', 'entity_id' => $id,
            'timestamp' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'), 'old_values' => '{}', 'new_values' => json_encode($facts, JSON_THROW_ON_ERROR)]);
    }
}
