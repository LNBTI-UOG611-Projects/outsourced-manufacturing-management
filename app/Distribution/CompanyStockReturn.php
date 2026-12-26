<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class CompanyStockReturn
{
    public function available(): bool
    {
        return DB::scalar("SELECT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid = 'iomdms.stock_handovers'::regclass AND conname = 'ck_company_return_receiver')") === true;
    }

    public function supervisorAuthorized(string $supervisor, string $zone): bool
    {
        $workforce = app(WeeklyStockWorkforce::class);

        return $workforce->activeAllocationSupervisor($supervisor)
            && $workforce->currentZone($supervisor, app(BusinessClock::class)->today())['zoneId'] === $zone;
    }

    public function allStopsComplete(string $assignment, string $route): bool
    {
        $stops = app(RouteExecution::class)->stops($assignment, $route)->get();

        return $stops->isNotEmpty() && $stops->pluck('stop_sequence')->all() === range(1, $stops->count())
            && $stops->every(fn ($stop): bool => $stop->status === 'completed' && $stop->arrived_at !== null && $stop->departed_at !== null);
    }

    public function arrival(stdClass $assignment): ?stdClass
    {
        return DB::table('iomdms.audit_logs')->where('entity_type', 'route_assignments')->where('entity_id', $assignment->assign_id)
            ->where('actor_user_id', $assignment->delivery_staff_id)->where('action', 'journey.company_arrived')->orderByDesc('timestamp')->first();
    }

    public function confirmArrival(Request $request, string $id, bool $simulate = false): void
    {
        app(BusinessClock::class)->assertWritable();
        abort_unless($this->available(), 409, 'Company return safeguards require the targeted migration.');
        abort_if($simulate && ! app(DriverStopArrival::class)->simulationAllowed(), 403);
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'latitude' => [$simulate ? 'nullable' : 'required', 'numeric', 'between:-90,90'],
            'longitude' => [$simulate ? 'nullable' : 'required', 'numeric', 'between:-180,180'], 'accuracy' => [$simulate ? 'nullable' : 'required', 'numeric', 'min:0'], 'captured_at' => [$simulate ? 'nullable' : 'required', 'date']]);
        DB::transaction(function () use ($request, $id, $simulate, $data): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $driver = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($driver->supportedRole() === UserRole::Driver, 403);
            $journey = app(RouteExecution::class)->lockedJourney($id, $driver->getKey(), CarbonImmutable::now());
            abort_unless($this->allStopsComplete($id, $journey['assignment']->route_id), 409, 'Complete all Worker stops before returning to Company.');
            if ($this->arrival($journey['assignment']) !== null) {
                return;
            }
            $company = SupervisorRoutePlanning::COMPANY;
            if (! $simulate) {
                DriverStopArrival::check($data, $company['latitude'], $company['longitude'], CarbonImmutable::now(), 'Company warehouse');
            }
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $driver->getKey(), 'entity_type' => 'route_assignments', 'entity_id' => $id,
                'action' => 'journey.company_arrived', 'timestamp' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'), 'old_values' => '{}',
                'new_values' => json_encode(['assignment' => $id, 'mode' => $simulate ? 'local_simulation' : 'device_gps', 'company' => $company,
                    'accuracy_m' => $simulate ? null : $data['accuracy'], 'captured_at' => $simulate ? null : $data['captured_at'], 'business_clock' => app(BusinessClock::class)->context()], JSON_THROW_ON_ERROR)]);
        }, 3);
    }

    /** @return Collection<int, stdClass> */
    private function collectedItems(stdClass $assignment): Collection
    {
        return DB::table('iomdms.stock_items as i')->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')
            ->join('iomdms.system_users as w', 'w.user_id', '=', 's.outside_worker_id')->join('iomdms.net_types as n', 'n.net_type_id', '=', 'i.net_type_id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('iomdms.stock_handovers as h')->join('iomdms.stock_handover_items as l', 'l.handover_id', '=', 'h.handover_id')
                ->whereColumn('l.stock_item_id', 'i.item_id')->whereColumn('h.stock_id', 's.stock_id')->where('h.route_assignment_id', $assignment->assign_id)
                ->where('h.type', 'worker_to_driver')->where('h.protocol_version', 2)->where('h.to_user_id', $assignment->delivery_staff_id)
                ->whereIn('h.status', ['completed', 'partial'])->whereColumn('h.receiver_confirmed_by', 'h.to_user_id')->whereColumn('l.verified_by', 'h.to_user_id')
                ->whereColumn('l.verified_at', 'h.receiver_confirmed_at')->where('l.verification_required', true)->where('l.outcome', 'transferred')->where('l.missing', false))
            ->orderBy('i.unique_net_no')->get(['i.*', 's.outside_worker_id', 's.week_start_date', 'w.name as worker_name', 'n.type_name']);
    }

    /** @return array{available: bool, arrived: bool, all_stops_completed: bool, totals: array<string, int>, stocks: list<array<string, mixed>>, settled: bool} */
    public function read(stdClass $assignment): array
    {
        $items = $this->collectedItems($assignment);
        $states = app(WorkerItemCustody::class)->evidence($items);
        $headers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $assignment->assign_id)->where('type', 'driver_to_company')->where('protocol_version', 3)->orderBy('offered_at')->orderBy('handover_id')->get();
        $lines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $headers->pluck('handover_id'))->get()->groupBy('handover_id');
        $last = [];
        $pending = [];
        foreach ($headers as $header) {
            foreach ($lines->get($header->handover_id, collect()) as $line) {
                $last[$line->stock_item_id] = ['header' => $header, 'line' => $line];
                if ($header->status === 'pending') {
                    $pending[$line->stock_item_id] = true;
                }
            }
        }
        $blocked = DB::table('iomdms.stock_item_discrepancies')->whereIn('stock_item_id', $items->pluck('item_id'))->where('category', 'missing_item')->where('status', 'open')
            ->whereIn('originating_handover_id', $headers->pluck('handover_id'))->pluck('stock_item_id')->all();
        $history = app(StockReceiptHistory::class)->forStocks(array_values($items->pluck('stock_id')->unique()->all()));
        $cards = [];
        $totals = ['collected' => $items->count(), 'with_driver' => 0, 'offered' => count($last), 'pending' => count($pending), 'received' => 0, 'not_received' => 0];
        foreach ($items->groupBy('stock_id') as $stockId => $stockItems) {
            $counts = ['with_driver' => 0, 'pending' => 0, 'received' => 0, 'not_received' => 0, 'offered' => 0];
            $eligible = [];
            foreach ($stockItems as $item) {
                $state = $states[$item->item_id];
                $entry = $last[$item->item_id] ?? null;
                $valid = $state['state'] !== 'needs_review' && ! $state['hasUnscopedTransfer'];
                $held = $valid && $state['holderKind'] === 'driver' && $state['holder'] === $assignment->delivery_staff_id && $state['holdingAssignment'] === $assignment->assign_id;
                $confirmed = $entry !== null && DriverHandovers::confirmedOutcome($entry['header'], $entry['line'], $entry['header']->to_user_id);
                $counts['with_driver'] += (int) $held;
                $counts['offered'] += (int) ($entry !== null);
                $counts['pending'] += (int) isset($pending[$item->item_id]);
                $counts['received'] += (int) ($valid && $confirmed && $entry['line']->outcome === 'transferred' && $state['holderKind'] === 'company' && $state['companyReceiptConfirmed']);
                $counts['not_received'] += (int) ($confirmed && $entry['line']->outcome === 'not_transferred');
                if ($held && ! isset($pending[$item->item_id]) && ! in_array($item->item_id, $blocked, true)
                    && TransferEligibility::snapshot(TransferOperation::Receive, $item, $state, $assignment->assign_id, $assignment->delivery_staff_id, CarbonImmutable::now()) !== null) {
                    $eligible[] = ['item_id' => $item->item_id, 'unique_net_no' => $item->unique_net_no, 'status' => $item->status];
                }
            }
            foreach (['with_driver', 'received', 'not_received'] as $key) {
                $totals[$key] += $counts[$key];
            }
            $status = match (true) {
                $counts['pending'] > 0 => 'Pending Supervisor Verification',
                $counts['received'] === $stockItems->count() => 'Fully Received by Company',
                $counts['not_received'] > 0 => $counts['received'] > 0 ? 'Partially Received by Company' : 'Failed Company Receipt',
                default => 'Not Yet Offered',
            };
            $first = $stockItems->first();
            $cards[] = ['stock_id' => $stockId, 'assignment_id' => $assignment->assign_id, 'worker_name' => $first->worker_name, 'week_start' => $first->week_start_date,
                'type_name' => $stockItems->pluck('type_name')->unique()->implode(', '), 'eligible' => $eligible, 'counts' => $counts, 'status' => $status,
                'ready' => $counts['received'] === $stockItems->count(),
                'history' => array_values(array_filter($history[$stockId] ?? [], fn ($h): bool => $h['type'] === 'driver_to_company' && $h['assignment_id'] === $assignment->assign_id))];
        }
        $pendingCollection = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $assignment->assign_id)->where('type', 'worker_to_driver')->where('status', 'pending')->exists();

        return ['available' => $this->available(), 'arrived' => $this->arrival($assignment) !== null, 'all_stops_completed' => $this->allStopsComplete($assignment->assign_id, $assignment->route_id), 'totals' => $totals, 'stocks' => $cards,
            'settled' => ! $pendingCollection && $totals['pending'] === 0 && $totals['received'] === $totals['collected']];
    }

    /** @return array<string, mixed> */
    public function offer(Request $request, string $id, string $stockId): array
    {
        app(BusinessClock::class)->assertWritable();
        abort_unless($this->available(), 409, 'Company return safeguards require the targeted migration.');
        $data = StockCustodyInput::validate($request);

        return DB::transaction(function () use ($request, $id, $stockId, $data): array {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Driver, 403);
            $journey = app(RouteExecution::class)->lockedJourney($id, $actor->getKey(), CarbonImmutable::now());
            $assignment = $journey['assignment'];
            $route = DB::table('iomdms.routes')->where('route_id', $assignment->route_id)->firstOrFail();
            abort_unless($this->allStopsComplete($id, $assignment->route_id) && $this->arrival($assignment) !== null, 409, 'Record Company arrival after all Worker stops are complete.');
            $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
            $items = $stock->items()->orderBy('item_id')->lockForUpdate()->get();
            $today = app(BusinessClock::class)->today()->toDateString();
            $supervisors = AssignmentPeriod::query($today, $today)->where('zone_id', $route->zone_id)->pluck('supervisor_id')->unique();
            abort_unless($supervisors->count() === 1 && $this->supervisorAuthorized($supervisors->sole(), $route->zone_id), 409, 'An active, eligible, uniquely assigned Zone Supervisor must receive this return.');
            $receiver = $supervisors->sole();
            abort_unless(app(WeeklyStockWorkforce::class)->lockCurrentZoneId($receiver, app(BusinessClock::class)->today()) === $route->zone_id, 409);
            User::query()->whereKey($receiver)->sharedLock()->firstOrFail();
            $prior = DB::table('iomdms.stock_handovers')->where('handover_id', $data['submission_id'])->first();
            if ($prior !== null) {
                $priorIds = DB::table('iomdms.stock_handover_items')->where('handover_id', $prior->handover_id)->pluck('stock_item_id')->sort()->values()->all();
                $ids = $data['item_ids'];
                sort($ids);
                abort_unless((int) $prior->protocol_version === 3 && $prior->from_user_id === $actor->getKey() && $prior->stock_id === $stockId
                    && $prior->route_assignment_id === $id && $priorIds === $ids, 409);

                return ['id' => $prior->handover_id, 'status' => $prior->status, 'saved' => false];
            }
            ReceiverVerification::assertNotPending($data['item_ids']);
            $card = collect($this->read($assignment)['stocks'])->firstWhere('stock_id', $stockId);
            abort_unless($card !== null && array_diff($data['item_ids'], array_column($card['eligible'], 'item_id')) === [], 409, 'Only collected Driver-held NETs without pending returns or unresolved return shortages can be offered.');
            $now = CarbonImmutable::now();
            $at = $now->format('Y-m-d H:i:s.uP');
            $rows = $items->whereIn('item_id', $data['item_ids'])->map(fn ($item): stdClass => (object) [...$item->getAttributes(), 'outside_worker_id' => $stock->outside_worker_id]);
            $states = app(WorkerItemCustody::class)->evidence($rows);
            $snapshots = [];
            foreach ($rows as $item) {
                $snapshot = TransferEligibility::snapshot(TransferOperation::Receive, $item, $states[$item->item_id], $id, $actor->getKey(), $now);
                abort_unless($snapshot !== null, 409);
                $snapshots[$item->item_id] = $snapshot;
            }
            DB::table('iomdms.stock_handovers')->insert(['handover_id' => $data['submission_id'], 'stock_id' => $stockId, 'route_assignment_id' => $id,
                'route_stop_visit_id' => null, 'from_user_id' => $actor->getKey(), 'to_user_id' => $receiver, 'type' => 'driver_to_company', 'protocol_version' => 3, 'status' => 'pending', 'handover_date' => $at, 'offered_at' => $at]);
            DB::table('iomdms.stock_handover_items')->insert(array_map(fn ($item): array => ['handover_id' => $data['submission_id'], 'stock_item_id' => $item, 'outcome' => 'pending', 'verification_required' => true], $data['item_ids']));
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'stock_handover', 'entity_id' => $data['submission_id'], 'action' => 'stock_handover.offered', 'timestamp' => $at,
                'old_values' => '{}', 'new_values' => json_encode(['assignment' => $id, 'visit' => null, 'stock' => $stockId, 'type' => 'driver_to_company', 'recipient' => $receiver,
                    'worker' => $stock->outside_worker_id, 'operation' => 'receipt', 'phase' => 'company_return', 'status' => 'pending', 'outcomes' => array_fill_keys($data['item_ids'], 'pending'), 'snapshots' => $snapshots], JSON_THROW_ON_ERROR)]);

            return ['id' => $data['submission_id'], 'status' => 'pending', 'saved' => true];
        }, 3);
    }
}
