<?php

namespace App\Distribution;

use App\Actions\StaffOnboarding;
use App\BusinessClock;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Manufacturing\HandoverManufacturing;
use App\Manufacturing\NetDiscrepancies;
use App\Manufacturing\NetManufacturingLifecycle;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;

final class ReceiverVerification
{
    public function __construct(private readonly RouteExecution $routes, private readonly WorkerItemCustody $custody, private readonly WeeklyStockWorkforce $workforce) {}

    public function actor(Request $request, bool $lock = false): User
    {
        $actor = User::query()->when($lock, fn ($query) => $query->sharedLock())->find($request->user()?->getAuthIdentifier());
        abort_unless($actor instanceof User && in_array($actor->supportedRole(), [UserRole::Supervisor, UserRole::Driver, UserRole::Worker], true)
            && EnforceActiveAccountSession::matchesSession($request, $actor) && StaffOnboarding::ready($actor, 'completed'), 403);

        return $actor;
    }

    /** @param list<string> $items */
    public static function assertNotPending(array $items): void
    {
        if (DB::table('iomdms.stock_handover_items')->whereIn('stock_item_id', $items)->where('verification_required', true)->where('outcome', 'pending')->exists()) {
            throw ValidationException::withMessages(['operation' => 'Some NETs already await receiver verification. Refresh before retrying.']);
        }
    }

    public static function receiptStatus(int $offered, int $received): string
    {
        if ($offered < 1 || $received < 0 || $received > $offered) {
            throw new InvalidArgumentException('Receipt counts must describe a nonempty offer.');
        }

        return $received === $offered ? 'completed' : ($received === 0 ? 'failed' : 'partial');
    }

    public static function journeyReceiptMatches(TransferOperation $operation, stdClass $header, stdClass $stop, string $driver): bool
    {
        return match ($operation) {
            TransferOperation::Deliver => $stop->status === 'arrived' && $stop->visit_id !== null
                && $stop->visit_id === $header->route_stop_visit_id && $header->from_user_id === $driver,
            TransferOperation::Dispatch, TransferOperation::Continue => $header->route_stop_visit_id === null
                && in_array($stop->status, ['pending', 'arrived'], true) && $header->to_user_id === $driver,
            TransferOperation::Collect => $stop->status === 'arrived' && $stop->visit_id !== null
                && $stop->visit_id === $header->route_stop_visit_id && $header->to_user_id === $driver
                && $header->from_user_id === $stop->outside_worker_id && (int) $header->protocol_version === 2,
            default => false,
        };
    }

    public static function dispatchPeriodMatches(string $stockWeek, string $scheduleDate, string $classification): bool
    {
        return $classification === 'unused_redispatch'
            || ($classification === 'initial_dispatch' && $stockWeek === $scheduleDate);
    }

    /** @return list<array<string, mixed>> */
    public function pending(Request $request): array
    {
        $actor = $this->actor($request);
        abort_unless(in_array($actor->supportedRole(), [UserRole::Driver, UserRole::Worker, UserRole::Supervisor], true), 403);
        $supervisorZone = $actor->supportedRole() === UserRole::Supervisor ? $this->workforce->currentZone($actor->getKey(), app(BusinessClock::class)->today())['zoneId'] : null;

        return array_values(DB::table('iomdms.stock_handovers as h')->join('iomdms.stocks as s', 's.stock_id', '=', 'h.stock_id')
            ->join('iomdms.system_users as worker', 'worker.user_id', '=', 's.outside_worker_id')
            ->join('iomdms.system_users as sender', 'sender.user_id', '=', 'h.from_user_id')
            ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->leftJoin('iomdms.net_types as net', 'net.net_type_id', '=', 's.net_type_id')
            ->where('h.to_user_id', $actor->getKey())->whereIn('h.protocol_version', [1, 2, 3])->where('h.status', 'pending')->whereNull('h.receiver_confirmed_at')
            ->when($actor->supportedRole() === UserRole::Supervisor, fn ($q) => $supervisorZone === null ? $q->whereRaw('false') : $q->where('r.zone_id', $supervisorZone)->where('h.protocol_version', 3))
            ->when($actor->supportedRole() === UserRole::Worker, fn ($q) => $q->where('s.outside_worker_id', $actor->getKey()))
            ->whereIn('h.type', match ($actor->supportedRole()) {
                UserRole::Supervisor => ['driver_to_company'], UserRole::Driver => ['company_to_driver', 'worker_to_driver'], default => ['driver_to_worker']
            })->orderBy('h.offered_at')->orderBy('h.handover_id')
            ->selectSub(DB::table('iomdms.stock_handover_items as offered_line')->selectRaw('count(*)')->whereColumn('offered_line.handover_id', 'h.handover_id'), 'offered_count')
            ->addSelect(['h.handover_id', 'h.stock_id', 'h.offered_at', 'h.type', 'worker.name as worker_name', 'sender.name as sender_name',
                'h.route_assignment_id', 'r.route_name', 'a.schedule_date', 's.week_start_date as stock_week', 'net.type_name'])->get()
            ->map(fn ($row): array => (array) $row)->all());
    }

    /** @return array<string, mixed> */
    public function details(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $header = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->where('to_user_id', $actor->getKey())
            ->whereIn('protocol_version', [1, 2, 3])->whereIn('type', ['company_to_driver', 'driver_to_worker', 'worker_to_driver', 'driver_to_company'])->firstOrFail();
        if ($header->type === 'driver_to_company') {
            $zone = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')->where('a.assign_id', $header->route_assignment_id)->value('r.zone_id');
            abort_unless($actor->supportedRole() === UserRole::Supervisor && (int) $header->protocol_version === 3 && is_string($zone) && app(CompanyStockReturn::class)->supervisorAuthorized($actor->getKey(), $zone), 404);
        }
        $items = DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_items as item', 'item.item_id', '=', 'line.stock_item_id')
            ->where('line.handover_id', $id)->orderBy('item.unique_net_no')->get(['item.item_id', 'item.unique_net_no', 'line.outcome', 'line.missing']);

        return ['handover_id' => $id, 'status' => $header->status, 'offered_at' => $header->offered_at,
            'receiver_confirmed_at' => $header->receiver_confirmed_at, 'items' => $items];
    }

    /** @return array{id: string, status: string, saved: bool} */
    public function confirm(Request $request, string $id): array
    {
        app(BusinessClock::class)->assertWritable();
        if ($request->user()?->supportedRole() === UserRole::Supervisor) {
            abort_unless(DB::table('iomdms.stock_handovers')->where('handover_id', $id)->where('type', 'driver_to_company')->where('protocol_version', 3)->exists(), 403);
        }
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'received_ids' => ['present', 'array', 'list', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'not_received_confirmed' => ['sometimes', 'boolean'], 'missing_description' => ['nullable', 'string', 'max:2000'], 'received_ids.*' => ['required', 'uuid', 'distinct:ignore_case']]);
        $received = array_map(strtolower(...), $data['received_ids']);
        sort($received, SORT_STRING);

        return DB::transaction(function () use ($request, $id, $received): array {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $candidate = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->where('to_user_id', $request->user()?->getAuthIdentifier())->firstOrFail();
            $stock = Stock::query()->whereKey($candidate->stock_id)->lockForUpdate()->firstOrFail();
            $actor = $this->actor($request, true);
            $header = DB::table('iomdms.stock_handovers')->where('handover_id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($header->to_user_id === $actor->getKey() && in_array((int) $header->protocol_version, [1, 2, 3], true)
                && (($header->type === 'company_to_driver' && $actor->supportedRole() === UserRole::Driver)
                    || ($header->type === 'worker_to_driver' && (int) $header->protocol_version === 2 && $actor->supportedRole() === UserRole::Driver && $header->from_user_id === $stock->outside_worker_id)
                    || ($header->type === 'driver_to_company' && (int) $header->protocol_version === 3 && $actor->supportedRole() === UserRole::Supervisor)
                    || ($header->type === 'driver_to_worker' && $actor->supportedRole() === UserRole::Worker && $stock->outside_worker_id === $actor->getKey())), 403);
            $lines = DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->orderBy('stock_item_id')->lockForUpdate()->get();
            if ($header->type === 'driver_to_company') {
                $zone = DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')->where('a.assign_id', $header->route_assignment_id)->value('r.zone_id');
                abort_unless(is_string($zone) && $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today()) === $zone, 403);
            }
            $offered = $lines->pluck('stock_item_id')->all();
            abort_if($offered === [] || array_diff($received, $offered) !== [], 422, 'Select only NETs in this offer.');
            if ($header->status !== 'pending') {
                $prior = $lines->where('outcome', 'transferred')->pluck('stock_item_id')->sort()->values()->all();
                abort_unless($header->receiver_confirmed_by === $actor->getKey() && $received === $prior, 409, 'This receipt was already confirmed with different results.');

                return ['id' => $id, 'status' => $header->status, 'saved' => false];
            }
            if (count($received) < count($offered) && ! $request->boolean('not_received_confirmed')) {
                throw ValidationException::withMessages(['not_received_confirmed' => 'Confirm that the unchecked NETs were not physically received.']);
            }
            $offer = DB::table('iomdms.audit_logs')->where('entity_type', 'stock_handover')->where('entity_id', $id)->where('action', 'stock_handover.offered')->sole();
            abort_unless($offer->actor_user_id === $header->from_user_id, 409);
            $facts = json_decode($offer->new_values, true, flags: JSON_THROW_ON_ERROR);
            $operation = TransferOperation::tryFrom($facts['operation'] ?? '');
            abort_unless(in_array($operation, [TransferOperation::Dispatch, TransferOperation::Continue, TransferOperation::Deliver, TransferOperation::Collect, TransferOperation::Receive], true)
                && $operation->direction() === $header->type && ($facts['stock'] ?? null) === $stock->getKey()
                && ($facts['recipient'] ?? null) === $actor->getKey(), 409);
            $now = CarbonImmutable::now();
            abort_if($now->lessThanOrEqualTo(CarbonImmutable::parse($header->offered_at)), 409, 'Retry receiver verification after the offer time.');
            $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $header->route_assignment_id)->firstOrFail();
            $this->routes->lockDriver($assignment->delivery_staff_id);
            $route = DB::table('iomdms.routes')->where('route_id', $assignment->route_id)->lockForUpdate()->firstOrFail();
            $current = DB::table('iomdms.route_assignments')->where('assign_id', $header->route_assignment_id)->lockForUpdate()->firstOrFail();
            abort_unless($current->delivery_staff_id === $assignment->delivery_staff_id && $current->route_id === $route->route_id && $route->status === 'approved', 409);
            $vehicle = DB::table('iomdms.vehicles')->where('vehicle_id', $current->vehicle_id)->sharedLock()->firstOrFail();
            abort_unless($vehicle->owner_delivery_staff_id === $current->delivery_staff_id
                && $this->routes->activeStaff($current->delivery_staff_id, UserRole::Driver, true)
                && $this->workforce->lockAllocationWorker($stock->outside_worker_id) === $route->zone_id
                && $this->workforce->activeVerifiedWorker($stock->outside_worker_id, lock: true), 403);
            if ($operation === TransferOperation::Receive) {
                $returns = app(CompanyStockReturn::class);
                abort_unless($header->from_user_id === $current->delivery_staff_id && $header->route_stop_visit_id === null
                    && $returns->supervisorAuthorized($actor->getKey(), $route->zone_id), 403);
                $journey = $this->routes->lockedJourney($current->assign_id, $current->delivery_staff_id, $now);
                $arrival = $returns->arrival($current);
                abort_unless(($facts['phase'] ?? null) === 'company_return' && $returns->allStopsComplete($current->assign_id, $current->route_id)
                    && $arrival !== null && CarbonImmutable::parse($arrival->timestamp)->lessThanOrEqualTo(CarbonImmutable::parse($header->offered_at)), 409);
                $collected = collect($returns->read($current)['stocks'])->firstWhere('stock_id', $stock->getKey());
                abort_unless($collected !== null, 409);
            } elseif (($facts['phase'] ?? null) === 'pre_journey') {
                $context = app(SupervisorStockCustody::class);
                $scope = $context->assignments($route->zone_id)->where('a.assign_id', $current->assign_id)->firstOrFail();
                abort_unless($header->to_user_id === $current->delivery_staff_id && $context->ready($scope)
                    && ! DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $current->assign_id)->exists()
                    && ! DB::table('iomdms.location_updates')->where('route_assignment_id', $current->assign_id)->exists(), 409);
            } else {
                $journey = $this->routes->lockedJourney($current->assign_id, $current->delivery_staff_id, $now);
                $stop = $journey['stops']->firstWhere('outside_worker_id', $stock->outside_worker_id);
                abort_unless($stop !== null && self::journeyReceiptMatches($operation, $header, $stop, $current->delivery_staff_id), 409);
            }
            abort_unless(DB::table('iomdms.route_stops')->where('route_id', $route->route_id)->where('outside_worker_id', $stock->outside_worker_id)->exists(), 409);
            if ($operation === TransferOperation::Collect) {
                abort_unless($stock->week_start_date->toDateString() === CarbonImmutable::parse($current->schedule_date)->subWeek()->toDateString(), 409);
            }
            $items = DB::table('iomdms.stock_items')->where('stock_id', $stock->getKey())->whereIn('item_id', $offered)->orderBy('item_id')->lockForUpdate()->get();
            abort_unless($items->count() === count($offered), 409);
            foreach ($items as $item) {
                $item->outside_worker_id = $stock->outside_worker_id;
            }
            $evidence = $this->custody->evidence($items);
            $snapshots = [];
            foreach ($items as $item) {
                $snapshot = TransferEligibility::snapshot($operation, $item, $evidence[$item->item_id], $current->assign_id, $current->delivery_staff_id, $now);
                abort_unless($snapshot !== null && HandoverManufacturing::same($facts['snapshots'][$item->item_id] ?? null, $snapshot), 409, 'NET ownership or manufacturing evidence changed; receipt cannot proceed.');
                if ($operation === TransferOperation::Dispatch) {
                    abort_unless(self::dispatchPeriodMatches($stock->week_start_date->toDateString(), $current->schedule_date, $snapshot['classification']), 409);
                }
                $snapshots[$item->item_id] = $snapshot;
            }
            $at = $now->format('Y-m-d H:i:s.uP');
            $missing = array_values(array_diff($offered, $received));
            $explanation = $missing === [] ? '' : NetDiscrepancies::description((string) $request->input('missing_description', ''), 'missing_description');
            $outcomes = [];
            foreach ($offered as $itemId) {
                $accepted = in_array($itemId, $received, true);
                $outcomes[$itemId] = $accepted ? 'transferred' : 'not_transferred';
                DB::table('iomdms.stock_handover_items')->where('handover_id', $id)->where('stock_item_id', $itemId)->update([
                    'outcome' => $outcomes[$itemId], 'verified_by' => $actor->getKey(), 'verified_at' => $at, 'missing' => ! $accepted,
                ]);
            }
            $status = self::receiptStatus(count($offered), count($received));
            DB::table('iomdms.stock_handovers')->where('handover_id', $id)->update([
                'status' => $status, 'handover_date' => $at, 'receiver_confirmed_by' => $actor->getKey(), 'receiver_confirmed_at' => $at,
            ]);
            if ($missing !== []) {
                app(NetDiscrepancies::class)->receipt($header, $missing, $explanation, $at);
            }
            if ($header->type === 'driver_to_worker') {
                app(NetManufacturingLifecycle::class)->accept($stock, $actor->getKey(), $received, $id, $at);
            }
            if ($operation === TransferOperation::Collect) {
                app(PreviousStockCollection::class)->finalize($stock, $received, $actor->getKey(), $id, $at);
                foreach ($received as $itemId) {
                    if (in_array($snapshots[$itemId]['status'], ['planned', 'in_progress'], true)) {
                        $snapshots[$itemId]['status'] = 'partially_completed';
                    }
                }
            }
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'stock_handover', 'entity_id' => $id,
                'action' => 'stock_'.$header->type, 'timestamp' => $at, 'old_values' => json_encode(['status' => 'pending'], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(array_replace($facts, ['status' => $status, 'outcomes' => $outcomes, 'snapshots' => $snapshots,
                    'receiver_verified' => true, 'offered_at' => $header->offered_at,
                    'received_net_numbers' => $items->whereIn('item_id', $received)->pluck('unique_net_no')->values()->all(),
                    'not_received_net_numbers' => $items->whereNotIn('item_id', $received)->pluck('unique_net_no')->values()->all(),
                    'not_received_acknowledged' => $request->boolean('not_received_confirmed'),
                    'reason' => $status === 'completed' ? null : 'Receiver confirmed the unselected NETs were not physically received; custody remains with the sender.']), JSON_THROW_ON_ERROR)]);

            return ['id' => $id, 'status' => $status, 'saved' => true];
        }, 3);
    }
}
