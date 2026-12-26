<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Manufacturing\NetManufacturingLifecycle;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

final class PreviousStockCollection
{
    /**
     * Read contexts are scoped to the arrived stop; no arrival or offer is created.
     *
     * @return array<string, array<string, mixed>>
     */
    public function workerContexts(string $worker): array
    {
        $contexts = [];
        if (! $this->available()) {
            return $contexts;
        }
        $assignments = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.route_stops as stop', 'stop.route_id', '=', 'r.route_id')
            ->join('iomdms.route_stop_visits as v', fn ($q) => $q->on('v.route_assignment_id', '=', 'a.assign_id')->on('v.route_stop_id', '=', 'stop.stop_id'))
            ->join('iomdms.outside_workers as w', 'w.user_id', '=', 'stop.outside_worker_id')->whereColumn('w.zone_id', 'r.zone_id')
            ->where('stop.outside_worker_id', $worker)->where('r.status', 'approved')->where('a.status', 'in_progress')->where('v.status', 'arrived')
            ->whereDate('a.schedule_date', app(BusinessClock::class)->today()->toDateString())->get(['a.*']);
        if ($assignments->count() !== 1) {
            return $contexts;
        }
        $assignment = $assignments->sole();
        foreach (DB::table('iomdms.stocks')->where('outside_worker_id', $worker)->whereDate('week_start_date', CarbonImmutable::parse($assignment->schedule_date)->subWeek()->toDateString())->get() as $stock) {
            $contexts[$stock->stock_id] = $this->card($assignment, $worker, $stock->stock_id);
        }

        return $contexts;
    }

    /**
     * Caller has already authorized the assignment.
     *
     * @return list<array<string, mixed>>
     */
    public function routeCards(stdClass $assignment, string $search = '', ?string $workerId = null): array
    {
        $previousWeek = CarbonImmutable::parse($assignment->schedule_date)->subWeek()->toDateString();
        $rows = DB::table('iomdms.route_stops as stop')->leftJoin('iomdms.stocks as s', fn ($join) => $join->on('s.outside_worker_id', '=', 'stop.outside_worker_id')->whereDate('s.week_start_date', $previousWeek))
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'stop.outside_worker_id')->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'u.user_id')
            ->leftJoin('iomdms.net_types as n', 'n.net_type_id', '=', 's.net_type_id')
            ->where('stop.route_id', $assignment->route_id)->when($workerId !== null, fn ($q) => $q->where('stop.outside_worker_id', $workerId))
            ->orderBy('stop.stop_sequence')->get(['s.stock_id', 'stop.outside_worker_id', 's.week_start_date', 'u.name', 'staff.employee_code', 'n.type_name', 'stop.stop_sequence']);
        $cards = [];
        foreach ($rows as $row) {
            if ($search !== '' && ! str_contains(mb_strtolower($row->name.' '.$row->employee_code), mb_strtolower($search))
                && ! DB::table('iomdms.stock_items')->where('stock_id', $row->stock_id)->where('unique_net_no', 'ilike', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%')->exists()) {
                continue;
            }
            if ($row->stock_id === null) {
                $cards[] = ['stock_id' => null, 'worker_name' => $row->name, 'employee_code' => $row->employee_code, 'type_name' => 'No Previous Stock to Collect',
                    'week_start' => $previousWeek, 'held' => 0, 'collected' => 0, 'accounted' => 0, 'ready' => true, 'pendingOffers' => [], 'history' => [], 'manufacturing' => []];

                continue;
            }
            $cards[] = $this->card($assignment, $row->outside_worker_id, $row->stock_id) + ['worker_name' => $row->name, 'employee_code' => $row->employee_code,
                'type_name' => $row->type_name, 'week_start' => $row->week_start_date, 'sequence' => $row->stop_sequence];
        }

        return $cards;
    }

    public function available(): bool
    {
        return DB::table('pg_constraint')->where('conname', 'ck_worker_collection_receiver')->exists();
    }

    /** @return array<string, mixed> */
    public function offer(Request $request, string $assignmentId, string $stockId): array
    {
        app(BusinessClock::class)->assertWritable();
        abort_unless($this->available(), 409, 'Collection safeguards require the reviewed collection migration.');
        $data = StockCustodyInput::validate($request);

        return DB::transaction(function () use ($request, $assignmentId, $stockId, $data): array {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Worker, 403);
            $stock = Stock::query()->whereKey($stockId)->where('outside_worker_id', $actor->getKey())->lockForUpdate()->firstOrFail();
            $journey = app(RouteExecution::class)->lockedJourney($assignmentId, null, CarbonImmutable::now());
            $assignment = $journey['assignment'];
            $stop = $journey['stops']->firstWhere('outside_worker_id', $actor->getKey());
            abort_unless($stop !== null && $stop->status === 'arrived' && $stop->visit_id !== null
                && app(RouteExecution::class)->next($journey['stops'])?->stop_id === $stop->stop_id
                && $stock->week_start_date->toDateString() === CarbonImmutable::parse($assignment->schedule_date)->subWeek()->toDateString()
                && app(WeeklyStockWorkforce::class)->lockAllocationWorker($actor->getKey()) === $stop->zone_id, 409);
            $prior = DB::table('iomdms.stock_handovers')->where('handover_id', $data['submission_id'])->first();
            if ($prior !== null) {
                $ids = DB::table('iomdms.stock_handover_items')->where('handover_id', $prior->handover_id)->pluck('stock_item_id')->sort()->values()->all();
                $selected = $data['item_ids'];
                sort($selected);
                abort_unless((int) $prior->protocol_version === 2 && $prior->from_user_id === $actor->getKey()
                    && $prior->stock_id === $stockId && $prior->route_assignment_id === $assignmentId && $ids === $selected, 409);

                return ['id' => $prior->handover_id, 'status' => $prior->status, 'saved' => false];
            }
            $items = DB::table('iomdms.stock_items')->where('stock_id', $stockId)->whereIn('item_id', $data['item_ids'])->orderBy('item_id')->lockForUpdate()->get();
            abort_unless($items->count() === count($data['item_ids']), 404);
            ReceiverVerification::assertNotPending($data['item_ids']);
            $already = $this->accounted($assignmentId, $stockId);
            abort_if(array_intersect($data['item_ids'], $already) !== [], 409, 'These NETs already have a finalized collection outcome for this journey.');
            foreach ($items as $item) {
                $item->outside_worker_id = $actor->getKey();
            }
            $states = app(WorkerItemCustody::class)->evidence($items);
            $at = CarbonImmutable::now();
            $snapshots = [];
            foreach ($items as $item) {
                $snapshot = TransferEligibility::snapshot(TransferOperation::Collect, $item, $states[$item->item_id], $assignmentId, $assignment->delivery_staff_id, $at);
                abort_unless($snapshot !== null && $item->status !== 'cancelled', 409, 'Only eligible Worker-held NETs can be offered. Cancelled material requires a separate authorized return policy.');
                $snapshots[$item->item_id] = $snapshot;
            }
            $time = $at->format('Y-m-d H:i:s.uP');
            $outcomes = array_fill_keys($data['item_ids'], 'pending');
            DB::table('iomdms.stock_handovers')->insert(['handover_id' => $data['submission_id'], 'stock_id' => $stockId,
                'route_assignment_id' => $assignmentId, 'route_stop_visit_id' => $stop->visit_id, 'from_user_id' => $actor->getKey(),
                'to_user_id' => $assignment->delivery_staff_id, 'type' => 'worker_to_driver', 'status' => 'pending', 'protocol_version' => 2,
                'offered_at' => $time, 'handover_date' => $time]);
            DB::table('iomdms.stock_handover_items')->insert(array_map(fn ($id): array => ['handover_id' => $data['submission_id'], 'stock_item_id' => $id, 'outcome' => 'pending', 'verification_required' => true], $data['item_ids']));
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'stock_handover', 'entity_id' => $data['submission_id'],
                'action' => 'stock_handover.offered', 'timestamp' => $time, 'old_values' => '{}', 'new_values' => json_encode([
                    'assignment' => $assignmentId, 'visit' => $stop->visit_id, 'stock' => $stockId, 'worker' => $actor->getKey(),
                    'type' => 'worker_to_driver', 'operation' => 'collection', 'recipient' => $assignment->delivery_staff_id, 'status' => 'pending',
                    'outcomes' => $outcomes, 'snapshots' => $snapshots,
                ], JSON_THROW_ON_ERROR)]);

            return ['id' => $data['submission_id'], 'status' => 'pending', 'saved' => true];
        }, 3);
    }

    /** @return list<string> */
    public function accounted(string $assignment, string $stock): array
    {
        return array_values(DB::table('iomdms.stock_handovers as h')->join('iomdms.stock_handover_items as l', 'l.handover_id', '=', 'h.handover_id')
            ->where('h.route_assignment_id', $assignment)->where('h.stock_id', $stock)->where('h.type', 'worker_to_driver')->where('h.protocol_version', 2)
            ->whereIn('h.status', ['completed', 'partial', 'failed'])->whereColumn('h.receiver_confirmed_by', 'h.to_user_id')
            ->whereColumn('l.verified_by', 'h.to_user_id')->whereColumn('l.verified_at', 'h.receiver_confirmed_at')
            ->where('l.verification_required', true)->whereIn('l.outcome', ['transferred', 'not_transferred'])->pluck('l.stock_item_id')->map(static fn ($id): string => $id)->values()->all());
    }

    public function ready(stdClass $assignment, string $worker, bool $lock = false): bool
    {
        $stocks = DB::table('iomdms.stocks')->where('outside_worker_id', $worker)
            ->whereDate('week_start_date', CarbonImmutable::parse($assignment->schedule_date)->subWeek()->toDateString())->orderBy('stock_id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        foreach ($stocks as $stock) {
            if (DB::table('iomdms.stock_handovers')->where('stock_id', $stock->stock_id)->where('route_assignment_id', $assignment->assign_id)
                ->where('type', 'worker_to_driver')->where('status', 'pending')->exists()) {
                return false;
            }
            $items = DB::table('iomdms.stock_items')->where('stock_id', $stock->stock_id)->orderBy('item_id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            foreach ($items as $item) {
                $item->outside_worker_id = $worker;
            }
            $states = app(WorkerItemCustody::class)->evidence($items);
            $accounted = $this->accounted($assignment->assign_id, $stock->stock_id);
            foreach ($items as $item) {
                $state = $states[$item->item_id];
                if ($state['state'] === 'needs_review' || $state['hasUnscopedTransfer']
                    || ($state['holderKind'] === 'worker' && $state['holder'] === $worker && ! in_array($item->item_id, $accounted, true))) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function card(stdClass $assignment, string $worker, string $stockId): array
    {
        $items = DB::table('iomdms.stock_items')->where('stock_id', $stockId)->orderBy('unique_net_no')->get();
        foreach ($items as $item) {
            $item->outside_worker_id = $worker;
        }
        $states = app(WorkerItemCustody::class)->evidence($items);
        $accounted = $this->accounted($assignment->assign_id, $stockId);
        $pending = DB::table('iomdms.stock_handover_items')->whereIn('stock_item_id', $items->pluck('item_id'))->where('verification_required', true)->where('outcome', 'pending')->pluck('stock_item_id')->all();
        $eligible = [];
        $held = 0;
        $collected = 0;
        $ready = true;
        $manufacturing = $items->countBy('status')->all();
        $manufacturing['problem_reported'] = DB::table('iomdms.stock_item_discrepancies')->whereIn('stock_item_id', $items->pluck('item_id'))
            ->where('category', 'manufacturing_defect')->where('status', 'open')->distinct()->count('stock_item_id');
        foreach ($items as $item) {
            $state = $states[$item->item_id];
            $held += (int) ($state['holderKind'] === 'worker' && $state['holder'] === $worker);
            $ready = $ready && $state['state'] !== 'needs_review' && ! $state['hasUnscopedTransfer']
                && ! ($state['holderKind'] === 'worker' && $state['holder'] === $worker && ! in_array($item->item_id, $accounted, true));
            $collected += (int) ($state['holderKind'] === 'driver' && $state['holdingAssignment'] === $assignment->assign_id);
            if (! in_array($item->item_id, [...$pending, ...$accounted], true) && $item->status !== 'cancelled'
                && TransferEligibility::snapshot(TransferOperation::Collect, $item, $state, $assignment->assign_id, $assignment->delivery_staff_id, CarbonImmutable::now()) !== null) {
                $eligible[] = ['item_id' => $item->item_id, 'unique_net_no' => $item->unique_net_no, 'status' => $item->status];
            }
        }
        $offers = DB::table('iomdms.stock_handovers as h')->join('iomdms.system_users as sender', 'sender.user_id', '=', 'h.from_user_id')
            ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->where('h.stock_id', $stockId)->where('h.route_assignment_id', $assignment->assign_id)->where('h.type', 'worker_to_driver')->where('h.protocol_version', 2)
            ->where('h.status', 'pending')->whereNull('h.receiver_confirmed_at')->get(['h.handover_id', 'h.type', 'h.offered_at', 'sender.name as sender_name', 'sender.name as worker_name', 'r.route_name']);

        return ['assignment_id' => $assignment->assign_id, 'stock_id' => $stockId, 'eligible' => $eligible, 'held' => $held, 'collected' => $collected,
            'history' => array_values(array_filter(app(StockReceiptHistory::class)->forStocks([$stockId])[$stockId] ?? [], fn ($h): bool => $h['type'] === 'worker_to_driver' && $h['assignment_id'] === $assignment->assign_id)),
            'accounted' => count($accounted), 'pendingOffers' => $offers->map(fn ($h): array => (array) $h + ['type_name' => 'Previous stock', 'schedule_date' => $assignment->schedule_date])->all(),
            'manufacturing' => $manufacturing, 'ready' => $ready && $offers->isEmpty()];
    }

    /**
     * Caller holds Stock and item locks inside independent Driver confirmation.
     *
     * @param  list<string>  $received
     */
    public function finalize(Stock $stock, array $received, string $driver, string $handover, string $at): void
    {
        foreach (DB::table('iomdms.stock_items')->where('stock_id', $stock->getKey())->whereIn('item_id', $received)->whereIn('status', ['planned', 'in_progress'])->get() as $item) {
            DB::table('iomdms.stock_items')->where('item_id', $item->item_id)->update(['status' => 'partially_completed']);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $driver, 'entity_type' => 'stock_item', 'entity_id' => $item->item_id,
                'action' => 'manufacturing.finalized_on_collection', 'timestamp' => $at,
                'old_values' => json_encode(['status' => $item->status, 'progress_percent' => (int) $item->progress_percent], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['status' => 'partially_completed', 'progress_percent' => (int) $item->progress_percent, 'handover_id' => $handover], JSON_THROW_ON_ERROR)]);
        }
        app(NetManufacturingLifecycle::class)->refreshStock($stock);
    }
}
