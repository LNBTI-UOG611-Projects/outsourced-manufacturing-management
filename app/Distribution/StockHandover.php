<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

final class StockHandover
{
    public function __construct(
        private readonly RouteExecution $routes,
        private readonly WeeklyStockWorkforce $workforce,
        private readonly WorkerItemCustody $custody,
    ) {}

    /** @return array{id: string, status: string, saved: bool} */
    public function issueBeforeJourney(Request $request, string $assignmentId, string $stockId): array
    {
        $context = app(SupervisorStockCustody::class);
        $context->actor($request);
        $data = StockCustodyInput::validate($request);

        app(BusinessClock::class)->assertWritable();

        return DB::transaction(function (Connection $db) use ($request, $assignmentId, $stockId, $data, $context): array {
            $this->assertReadCommitted($db);
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $actor = $context->actor($request);
            $zone = $this->workforce->lockCurrentZoneId($actor->getKey(), $now->setTimezone(Stock::BUSINESS_TIMEZONE));
            abort_unless($zone !== null, 403);
            $actor = $context->actor($request, lock: true);
            $candidate = $context->assignment($actor, $assignmentId);
            $this->routes->lockDriver($candidate->delivery_staff_id);
            DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->lockForUpdate()->firstOrFail();
            DB::table('iomdms.route_assignments')->where('assign_id', $assignmentId)->lockForUpdate()->firstOrFail();
            DB::table('iomdms.vehicles')->where('vehicle_id', $candidate->vehicle_id)->sharedLock()->firstOrFail();
            $assignment = $context->assignment($actor, $assignmentId);
            abort_unless($assignment->route_id === $candidate->route_id && $assignment->delivery_staff_id === $candidate->delivery_staff_id
                && $assignment->vehicle_id === $candidate->vehicle_id && $assignment->zone_id === $zone, 409);
            abort_unless($this->workforce->lockAllocationWorker($stock->outside_worker_id) === $zone, 404);
            abort_unless($context->stocks($assignment)->where('stock.stock_id', $stockId)->exists(), 404);
            $outcomes = array_fill_keys($data['item_ids'], 'pending');
            ksort($outcomes, SORT_STRING);
            $payload = ['assignment' => $assignmentId, 'visit' => null, 'stock' => $stockId, 'type' => 'company_to_driver',
                'recipient' => $assignment->delivery_staff_id, 'outcomes' => $outcomes, 'reason' => null, 'operation' => 'dispatch',
                'phase' => 'pre_journey', 'route' => $assignment->route_id, 'zone' => $zone, 'schedule_date' => $assignment->schedule_date, 'worker' => $stock->outside_worker_id];
            $prior = DB::table('iomdms.stock_handovers')->where('handover_id', $data['submission_id'])->first();
            if ($prior !== null) {
                return $this->replay($prior, $actor->getKey(), $payload);
            }
            abort_unless($this->routes->activeStaff($assignment->delivery_staff_id, UserRole::Driver, lock: true)
                && $this->workforce->activeVerifiedWorker($stock->outside_worker_id, lock: true), 403);
            if (! $context->ready($assignment) || $stock->status->value !== 'nets_assigned') {
                $this->routes->invalid('Stock can be issued only before the approved journey starts, with an eligible Driver and registered available vehicle.');
            }
            if (DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $assignmentId)->exists()
                || DB::table('iomdms.location_updates')->where('route_assignment_id', $assignmentId)->exists()) {
                $this->routes->invalid('This journey already has operational activity.');
            }
            $items = DB::table('iomdms.stock_items')->where('stock_id', $stockId)->orderBy('item_id')->lockForUpdate()->get();
            if ($items->count() !== (int) $stock->getRawOriginal('planned_quantity') || $stock->net_type_id === null
                || $items->contains(fn (stdClass $item) => $item->net_type_id !== $stock->net_type_id || $item->status !== 'planned')) {
                $this->routes->invalid('The NET allocation is inconsistent or manufacturing has started.');
            }
            if (array_diff($data['item_ids'], $items->pluck('item_id')->all()) !== []) {
                abort(404);
            }
            if (CompanyReceiptFinalization::shortages($data['item_ids']) !== []) {
                $this->routes->invalid('Finalized not-received NETs remain Company shortages and cannot be offered again in this delivery workflow.');
            }
            ReceiverVerification::assertNotPending($data['item_ids']);
            foreach ($items as $item) {
                $item->outside_worker_id = $stock->outside_worker_id;
            }
            $evidence = $this->custody->evidence($items);
            $now = CarbonImmutable::now();
            $snapshots = [];
            foreach ($items->whereIn('item_id', $data['item_ids']) as $item) {
                $snapshot = TransferEligibility::snapshot(TransferOperation::Dispatch, $item, $evidence[$item->item_id], $assignmentId, $assignment->delivery_staff_id, $now);
                if ($snapshot === null || $snapshot['classification'] !== 'initial_dispatch') {
                    $this->routes->invalid('One or more selected NETs have already been issued or have conflicting custody. Refresh before retrying.');
                }
                $snapshots[$item->item_id] = $snapshot;
            }
            $status = 'pending';
            $created = DB::table('iomdms.stock_handovers')->insertOrIgnore(['handover_id' => $data['submission_id'], 'stock_id' => $stockId,
                'route_assignment_id' => $assignmentId, 'route_stop_visit_id' => null, 'from_user_id' => $actor->getKey(),
                'to_user_id' => $assignment->delivery_staff_id, 'type' => 'company_to_driver', 'handover_date' => $this->time($now),
                'offered_at' => $this->time($now), 'protocol_version' => 1, 'status' => $status]);
            if ($created === 0) {
                return $this->replay(DB::table('iomdms.stock_handovers')->where('handover_id', $data['submission_id'])->firstOrFail(), $actor->getKey(), $payload);
            }
            DB::table('iomdms.stock_handover_items')->insert(array_map(fn (string $id): array => ['handover_id' => $data['submission_id'], 'stock_item_id' => $id, 'outcome' => 'pending', 'verification_required' => true], array_keys($outcomes)));
            $this->audit($actor->getKey(), 'stock_handover', $data['submission_id'], 'stock_handover.offered', $now, [], $payload + ['status' => $status, 'snapshots' => $snapshots]);

            return ['id' => $data['submission_id'], 'status' => $status, 'saved' => true];
        }, 3);
    }

    /** @return array{id: string, status: string, saved: bool} */
    public function authorizeCollection(string $actor, string $assignmentId, string $stockId, string $kind, ?string $until, string $reason): array
    {
        return DB::transaction(function (Connection $db) use ($actor, $assignmentId, $stockId, $kind, $until, $reason): array {
            $this->assertReadCommitted($db);
            app(BusinessClock::class)->assertWritable();
            $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $zone = $this->workforce->lockCurrentZoneId($actor, $now->setTimezone(Stock::BUSINESS_TIMEZONE));
            abort_unless($zone !== null, 403);
            ['assignment' => $assignment, 'stops' => $stops] = $this->routes->lockedJourney($assignmentId, null, $now, zone: $zone);
            $stop = $stops->firstWhere('outside_worker_id', $stock->outside_worker_id);
            abort_unless($stop !== null && $this->workforce->lockAllocationWorker($stock->outside_worker_id) === $zone, 404);
            abort_unless($this->routes->activeStaff($actor, UserRole::Supervisor, lock: true), 403);
            $now = CarbonImmutable::now();
            $local = $now->setTimezone(Stock::BUSINESS_TIMEZONE);
            $today = $local->toDateString();
            abort_unless($this->workforce->currentZone($actor, $local)['zoneId'] === $zone, 403);
            if ($assignment->schedule_date !== $today || $stock->status->value === 'cancelled'
                || ! in_array($stop->status, ['pending', 'arrived'], true) || trim($reason) === ''
                || ! in_array($kind, ['early', 'extension'], true)
                || ($kind === 'extension' && ($until === null || $until < $stock->week_start_date->addWeek()->toDateString() || $until <= $today))) {
                $this->routes->invalid('Choose an open stop and an extension date after today and the production week.');
            }
            $this->audit($actor, 'stock', $stockId, 'stock_collection_window', $now, [], [
                'kind' => $kind, 'until' => $kind === 'early' ? $today : $until, 'assignment' => $assignmentId,
                'worker' => $stock->outside_worker_id, 'zone' => $zone, 'reason' => $reason,
            ]);

            return ['id' => $stockId, 'status' => $kind, 'saved' => true];
        }, 3);
    }

    /** @return array{id: string, status: string, saved: bool} */
    public function visit(string $driver, string $assignmentId, string $stopId, string $action, ?string $reason, bool $strictDelivery = false): array
    {
        return DB::transaction(function (Connection $db) use ($driver, $assignmentId, $stopId, $action, $reason, $strictDelivery): array {
            $this->assertReadCommitted($db);
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            ['assignment' => $assignment, 'stops' => $stops] = $this->routes->lockedJourney($assignmentId, $driver, CarbonImmutable::now());
            $stop = $stops->firstWhere('stop_id', $stopId);
            abort_unless($stop !== null, 404);
            abort_unless($this->workforce->lockAllocationWorker($stop->outside_worker_id) === $stop->zone_id, 409);

            $target = match ($action) {
                'arrive' => 'arrived',
                'depart' => 'completed',
                'skip' => 'skipped',
                default => abort(404),
            };
            $auditAction = 'route_stop_'.$target;
            if ($stop->status === $target && $stop->visit_id !== null) {
                $previous = $this->auditQuery('route_stop_visit', $stop->visit_id, $auditAction)->first();
                if ($previous?->actor_user_id === $driver && (json_decode($previous->new_values, true)['reason'] ?? null) === $reason) {
                    return ['id' => $stop->visit_id, 'status' => $target, 'saved' => false];
                }
                $this->routes->invalid('This visit action has already been recorded with different evidence.');
            }
            if ($this->routes->next($stops)?->stop_id !== $stopId || $stop->status !== ($action === 'depart' ? 'arrived' : 'pending')) {
                $this->routes->invalid('Use the next eligible stop in the approved order.');
            }
            $now = CarbonImmutable::now();
            if ($assignment->schedule_date !== app(BusinessClock::class)->today()->toDateString()) {
                $this->routes->invalid('The current business day no longer matches this journey.');
            }
            $latest = $stop->visit_id === null ? null : DB::table('iomdms.stock_handovers')->where('route_stop_visit_id', $stop->visit_id)->max('handover_date');
            if ($action === 'depart') {
                // Existing collection/return journeys retain their departure rules. New pre-journey delivery cannot bypass completion through this legacy endpoint.
                $modernDelivery = $strictDelivery || PreJourneyDispatch::hasInitialOffers($assignmentId);
                $deliveryReady = false;
                if ($modernDelivery) {
                    if ($stops->pluck('stop_sequence')->all() !== range(1, $stops->count()) || $stops->contains(fn ($prior) => $prior->stop_sequence < $stop->stop_sequence && $prior->status !== 'completed')) {
                        $this->routes->invalid('Complete every preceding stop in the approved order.');
                    }
                    $deliveryReady = app(StopDeliveryReadiness::class)->forWorker($assignment, $stop->outside_worker_id, $driver);
                    if (! $deliveryReady) {
                        $this->routes->invalid('Finalize every Worker receipt and resolve all Driver-held NETs for this stop before completing it.');
                    }
                    if (! app(PreviousStockCollection::class)->ready($assignment, $stop->outside_worker_id, lock: true)) {
                        $this->routes->invalid('Finalize collection outcomes for every previous-week Worker-held NET before completing this stop.');
                    }
                }
                if (DB::table('iomdms.stock_handovers')->where('route_stop_visit_id', $stop->visit_id)->where('status', 'pending')->exists()) {
                    $this->routes->invalid('Wait for the Worker to verify every pending NET offer before leaving this stop.');
                }
                if (($latest === null && $reason === null && ! $deliveryReady) || ($latest !== null && CarbonImmutable::parse($latest)->greaterThan($now))
                    || CarbonImmutable::parse($stop->arrived_at)->greaterThan($now)) {
                    $this->routes->invalid('Explain a departure without a handover, and check the visit chronology.');
                }
            } elseif ($latest !== null || ($action === 'skip' && $reason === null)) {
                $this->routes->invalid('A skipped stop requires a reason and cannot have existing handover evidence.');
            }

            $visitId = $stop->visit_id;
            $values = ['status' => $target];
            if ($action === 'arrive') {
                $values['arrived_at'] = $this->time($now);
            }
            if ($action === 'depart') {
                $values['departed_at'] = $this->time($now);
            }
            $visits = DB::table('iomdms.route_stop_visits');
            if ($visitId === null) {
                $visitId = $visits->insertGetId($values + [
                    'route_assignment_id' => $assignmentId, 'route_id' => $assignment->route_id, 'route_stop_id' => $stopId,
                ], 'visit_id');
            } else {
                $visits->where('visit_id', $visitId)->update($values);
            }
            $this->audit($driver, 'route_stop_visit', $visitId, $auditAction, $now, ['status' => $stop->status], $values + [
                'assignment' => $assignmentId, 'route' => $assignment->route_id, 'stop' => $stopId,
                'worker' => $stop->outside_worker_id, 'reason' => $reason,
            ]);

            return ['id' => $visitId, 'status' => $target, 'saved' => true];
        }, 3);
    }

    /**
     * @param  array<string, string>  $outcomes
     * @return array{id: string, status: string, saved: bool}
     */
    public function transfer(string $actor, string $assignmentId, ?string $visitId, string $stockId, string $submission, array $outcomes, ?string $reason, TransferOperation $operation, ?Request $authenticatedRequest = null): array
    {
        ksort($outcomes);
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        $role = $operation->role();
        $office = $role === UserRole::Supervisor;
        abort_unless($operation->workerVisit() === ($visitId !== null), 404);
        abort_unless($this->routes->activeStaff($actor, $role), 403);
        if ($outcomes === [] || count($outcomes) > Stock::MAX_PLANNED_QUANTITY || array_diff($outcomes, ['transferred', 'not_transferred']) !== []) {
            $this->routes->invalid('Select valid individual item outcomes.');
        }
        $requiresReceiver = in_array($operation, [TransferOperation::Dispatch, TransferOperation::Continue, TransferOperation::Deliver], true);
        if ($operation === TransferOperation::Collect && PreJourneyDispatch::hasInitialOffers($assignmentId)) {
            $this->routes->invalid('The Worker must offer previous stock; the Driver independently verifies the collection.');
        }
        if ($operation === TransferOperation::Receive && PreJourneyDispatch::hasInitialOffers($assignmentId)) {
            $this->routes->invalid('The Driver must offer collected stock; Company receipt requires independent Supervisor verification.');
        }
        if ($requiresReceiver) {
            $outcomes = array_fill_keys(array_keys($outcomes, 'transferred', true), 'pending');
            if ($outcomes === []) {
                $this->routes->invalid('Select at least one NET to offer to the receiver.');
            }
        }
        $transferred = count(array_keys($outcomes, 'transferred', true));
        $status = $requiresReceiver ? 'pending' : ($transferred === count($outcomes) ? 'completed' : ($transferred === 0 ? 'failed' : 'partial'));
        if (($operation === TransferOperation::Continue || (! $requiresReceiver && $status !== 'completed')) && $reason === null) {
            $this->routes->invalid('Enter an operational reason for the partial or failed transfer.');
        }
        $type = $operation->direction();

        return DB::transaction(function (Connection $db) use ($actor, $assignmentId, $visitId, $stockId, $submission, $outcomes, $reason, $operation, $office, $role, $status, $type, $requiresReceiver, $authenticatedRequest): array {
            $this->assertReadCommitted($db);
            app(BusinessClock::class)->assertWritable();
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $zone = $office ? $this->workforce->lockCurrentZoneId($actor, $now->setTimezone(Stock::BUSINESS_TIMEZONE)) : null;
            abort_if($office && $zone === null, 403);
            $prior = DB::table('iomdms.stock_handovers')->where('handover_id', $submission)->first();
            ['assignment' => $assignment, 'stops' => $stops] = $this->routes->lockedJourney($assignmentId, $office ? null : $actor, $now, historical: $prior !== null, zone: $zone);
            $worker = $stock->outside_worker_id;
            $stop = $stops->firstWhere('outside_worker_id', $worker);
            abort_unless($stop !== null && ($office || $stop->visit_id === $visitId), 404);
            if ($office) {
                abort_unless($this->workforce->lockAllocationWorker($worker) === $zone, 404);
                abort_unless($this->workforce->currentZone($actor, CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'] === $zone, 403);
            }
            abort_unless($office || $this->workforce->lockAllocationWorker($worker) === $stop->zone_id, 403);
            abort_unless($this->routes->activeStaff($actor, $role, lock: true), 403);
            if ($requiresReceiver) {
                abort_unless($authenticatedRequest !== null, 403);
                $authenticatedActor = app(ReceiverVerification::class)->actor($authenticatedRequest, true);
                abort_unless($authenticatedActor->getKey() === $actor && $authenticatedActor->supportedRole() === $role, 403);
            }
            [$sender, $recipient] = match ($operation) {
                TransferOperation::Dispatch, TransferOperation::Continue => [$actor, $assignment->delivery_staff_id],
                TransferOperation::Deliver => [$actor, $worker],
                TransferOperation::Collect => [$worker, $actor],
                TransferOperation::Receive => [$assignment->delivery_staff_id, $actor],
            };
            $payload = [
                'assignment' => $assignmentId, 'visit' => $visitId, 'stock' => $stockId,
                'type' => $type, 'recipient' => $recipient, 'outcomes' => $outcomes, 'reason' => $reason, 'operation' => $operation->value,
            ];
            if ($prior !== null) {
                return $this->replay($prior, $actor, $payload);
            }

            if ($operation === TransferOperation::Receive) {
                if ($this->routes->next($stops) !== null) {
                    $this->routes->invalid('Complete or skip every journey stop before company receipt.');
                }
            } elseif (! in_array($stop->status, $office ? ['pending', 'arrived'] : ['arrived'], true)) {
                $this->routes->invalid('The Worker stop is not open for this transfer.');
            }
            if (! in_array($operation, [TransferOperation::Collect, TransferOperation::Receive], true)) {
                abort_unless($this->workforce->activeVerifiedWorker($worker, lock: true), 403);
            }

            $rows = DB::table('iomdms.stock_items')->where('stock_id', $stockId);
            $items = (clone $rows)->whereIn('item_id', array_keys($outcomes))->orderBy('item_id')->lockForUpdate()->get();
            abort_unless($items->count() === count($outcomes), 404);
            $summary = $rows->selectRaw("count(*) as allocated, count(*) FILTER (WHERE status <> 'planned') as started, count(*) FILTER (WHERE status IN ('completed','verified')) as manufactured")->firstOrFail();
            if ((int) $summary->allocated !== (int) $stock->getRawOriginal('planned_quantity')
                || ! in_array($stock->status->value, ['planned', 'nets_assigned', 'in_progress', 'completed'], true)
                || (in_array($stock->status->value, ['planned', 'nets_assigned'], true) && (int) $summary->started !== 0)
                || ($stock->status->value === 'in_progress' && ((int) $summary->started === 0 || $summary->manufactured === $summary->allocated))
                || ($stock->status->value === 'completed' && $summary->manufactured !== $summary->allocated)) {
                $this->routes->invalid('The Stock is cancelled or the allocation is inconsistent.');
            }

            foreach ($items as $item) {
                $item->outside_worker_id = $worker;
            }
            $evidence = $this->custody->evidence($items);
            $now = CarbonImmutable::now();
            $scheduledToday = $assignment->schedule_date === app(BusinessClock::class)->today()->toDateString();
            if (! $scheduledToday) {
                $this->routes->invalid('The current business day no longer matches this journey.');
            }
            abort_if($office && $this->workforce->currentZone($actor, $now->setTimezone(Stock::BUSINESS_TIMEZONE))['zoneId'] !== $zone, 403);
            if ($operation === TransferOperation::Collect && ! CollectionWindow::allows($stock, $assignmentId, $now)) {
                $this->routes->invalid('Collection is outside the authorized window for this Stock.');
            }
            $snapshots = [];
            if (in_array($operation, [TransferOperation::Dispatch, TransferOperation::Continue], true)
                && CompanyReceiptFinalization::shortages(array_keys($outcomes)) !== []) {
                $this->routes->invalid('Finalized not-received NETs cannot be re-offered in this delivery workflow.');
            }
            if ($requiresReceiver) {
                ReceiverVerification::assertNotPending(array_keys($outcomes));
            }
            foreach ($items as $item) {
                $snapshot = TransferEligibility::snapshot($operation, $item, $evidence[$item->item_id], $assignmentId, $assignment->delivery_staff_id, $now);
                if ($snapshot === null) {
                    $this->routes->invalid('One or more nets are ineligible or have conflicting custody. Refresh before retrying.');
                }
                if ($operation === TransferOperation::Dispatch && ! ReceiverVerification::dispatchPeriodMatches(
                    $stock->week_start_date->toDateString(), $assignment->schedule_date, $snapshot['classification'],
                )) {
                    $this->routes->invalid('New NET issuance must match the route delivery week.');
                }
                if ($operation === TransferOperation::Receive && in_array($snapshot['classification'], ['unused_stock', 'undelivered_continuation'], true) && $reason === null) {
                    $this->routes->invalid('Enter an operational reason for returning an undelivered net.');
                }
                $snapshots[$item->item_id] = $snapshot;
            }
            $handovers = DB::table('iomdms.stock_handovers');
            $created = $handovers->insertOrIgnore([
                'handover_id' => $submission, 'stock_id' => $stockId, 'route_assignment_id' => $assignmentId, 'route_stop_visit_id' => $visitId,
                'from_user_id' => $sender, 'to_user_id' => $recipient, 'type' => $type, 'status' => $status,
                'handover_date' => $this->time($now), 'offered_at' => $this->time($now),
            ]);
            if ($created === 0) {
                return $this->replay($handovers->where('handover_id', $submission)->firstOrFail(), $actor, $payload);
            }
            DB::table('iomdms.stock_handover_items')->insert(array_map(
                fn (string $id, string $outcome) => ['handover_id' => $submission, 'stock_item_id' => $id, 'outcome' => $outcome, 'verification_required' => $requiresReceiver],
                array_keys($outcomes), array_values($outcomes),
            ));
            $this->audit($actor, 'stock_handover', $submission, $requiresReceiver ? 'stock_handover.offered' : 'stock_'.$type, $now, [], $payload + [
                'status' => $status, 'worker' => $worker, 'snapshots' => $snapshots,
            ]);

            return ['id' => $submission, 'status' => $status, 'saved' => true];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: string, status: string, saved: bool}
     */
    private function replay(stdClass $prior, string $actor, array $payload): array
    {
        $newIssuance = (int) $prior->protocol_version === 1 && in_array($prior->type, ['company_to_driver', 'driver_to_worker'], true);
        $audit = $this->auditQuery('stock_handover', $prior->handover_id, $newIssuance ? 'stock_handover.offered' : 'stock_'.$prior->type)->first();
        abort_unless($audit?->actor_user_id === $actor, 404);
        $record = json_decode($audit->new_values, true, flags: JSON_THROW_ON_ERROR);
        $record['operation'] ??= match ($prior->type) {
            'company_to_driver' => 'dispatch',
            'driver_to_worker' => 'delivery',
            default => null,
        };
        if (isset($record['outcomes'])) {
            ksort($record['outcomes']);
        }
        if (array_replace($payload, array_intersect_key($record, $payload)) !== $payload
            || count(array_intersect_key($record, $payload)) !== count($payload)) {
            $this->routes->invalid('This submission ID already belongs to a different transfer.');
        }

        return ['id' => $prior->handover_id, 'status' => $prior->status, 'saved' => false];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(string $actor, string $type, string $id, string $action, CarbonImmutable $now, array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor, 'action' => $action, 'entity_type' => $type, 'entity_id' => $id,
            'timestamp' => $this->time($now), 'old_values' => json_encode($before, JSON_THROW_ON_ERROR), 'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }

    private function auditQuery(string $type, string $id, string $action): Builder
    {
        return DB::table('iomdms.audit_logs')->where('entity_type', $type)->where('entity_id', $id)->where('action', $action);
    }

    private function assertReadCommitted(Connection $db): void
    {
        if ($db->transactionLevel() === 1) {
            $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        } elseif ($db->scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new LogicException('Stock handovers require Read Committed isolation.');
        }
    }

    private function time(CarbonImmutable $now): string
    {
        return $now->format('Y-m-d H:i:s.uP');
    }
}
