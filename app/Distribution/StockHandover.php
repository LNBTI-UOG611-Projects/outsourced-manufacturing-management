<?php

namespace App\Distribution;

use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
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
    public function visit(string $driver, string $assignmentId, string $stopId, string $action, ?string $reason): array
    {
        return DB::transaction(function (Connection $db) use ($driver, $assignmentId, $stopId, $action, $reason): array {
            $this->assertReadCommitted($db);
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
            if ($assignment->schedule_date !== $now->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString()) {
                $this->routes->invalid('The current business day no longer matches this journey.');
            }
            $latest = $stop->visit_id === null ? null : DB::table('iomdms.stock_handovers')->where('route_stop_visit_id', $stop->visit_id)->max('handover_date');
            if ($action === 'depart') {
                if (($latest === null && $reason === null) || ($latest !== null && CarbonImmutable::parse($latest)->greaterThan($now))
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
    public function transfer(string $actor, string $assignmentId, ?string $visitId, string $stockId, string $submission, array $outcomes, ?string $reason): array
    {
        ksort($outcomes);
        $dispatch = $visitId === null;
        $role = $dispatch ? UserRole::Supervisor : UserRole::Driver;
        abort_unless($this->routes->activeStaff($actor, $role), 403);
        if ($outcomes === [] || count($outcomes) > Stock::MAX_PLANNED_QUANTITY || array_diff($outcomes, ['transferred', 'not_transferred']) !== []) {
            $this->routes->invalid('Select valid individual item outcomes.');
        }
        $transferred = count(array_keys($outcomes, 'transferred', true));
        $status = $transferred === count($outcomes) ? 'completed' : ($transferred === 0 ? 'failed' : 'partial');
        if ($status !== 'completed' && $reason === null) {
            $this->routes->invalid('Enter an operational reason for the partial or failed transfer.');
        }
        $type = $dispatch ? 'company_to_driver' : 'driver_to_worker';

        return DB::transaction(function (Connection $db) use ($actor, $assignmentId, $visitId, $stockId, $submission, $outcomes, $reason, $dispatch, $role, $status, $type): array {
            $this->assertReadCommitted($db);
            $stock = Stock::query()->whereKey($stockId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $zone = $dispatch ? $this->workforce->lockCurrentZoneId($actor, $now->setTimezone(Stock::BUSINESS_TIMEZONE)) : null;
            abort_if($dispatch && $zone === null, 403);
            $prior = DB::table('iomdms.stock_handovers')->where('handover_id', $submission)->first();
            ['assignment' => $assignment, 'stops' => $stops] = $this->routes->lockedJourney($assignmentId, $dispatch ? null : $actor, $now, historical: $prior !== null, zone: $zone);
            $worker = $stock->outside_worker_id;
            $stop = $stops->firstWhere('outside_worker_id', $worker);
            if ($dispatch) {
                abort_unless($stop !== null && $this->workforce->lockAllocationWorker($worker) === $zone, 404);
                abort_unless($this->workforce->currentZone($actor, CarbonImmutable::today(Stock::BUSINESS_TIMEZONE))['zoneId'] === $zone, 403);
            }
            abort_unless($this->routes->activeStaff($actor, $role, lock: true), 403);
            $recipient = $dispatch ? $assignment->delivery_staff_id : $worker;
            $payload = [
                'assignment' => $assignmentId, 'visit' => $visitId, 'stock' => $stockId,
                'type' => $type, 'recipient' => $recipient, 'outcomes' => $outcomes, 'reason' => $reason,
            ];
            if ($prior !== null) {
                return $this->replay($prior, $actor, $payload);
            }

            abort_unless($stop !== null && ($dispatch || $stop->visit_id === $visitId), 404);
            if (! in_array($stop->status, $dispatch ? ['pending', 'arrived'] : ['arrived'], true)) {
                $this->routes->invalid('The Worker stop is not open for this transfer.');
            }
            abort_unless(($dispatch || $this->workforce->lockAllocationWorker($worker) === $stop->zone_id)
                && $this->workforce->activeVerifiedWorker($worker, lock: true), 403);

            $rows = DB::table('iomdms.stock_items')->where('stock_id', $stockId);
            $items = (clone $rows)->whereIn('item_id', array_keys($outcomes))->orderBy('item_id')->lockForUpdate()->get();
            abort_unless($items->count() === count($outcomes), 404);
            $summary = $rows->selectRaw("count(*) as allocated, count(*) FILTER (WHERE status <> 'planned') as started, count(*) FILTER (WHERE status IN ('completed','verified')) as manufactured")->firstOrFail();
            if ((int) $summary->allocated !== (int) $stock->getRawOriginal('planned_quantity')
                || ! in_array($stock->status->value, ['planned', 'in_progress'], true)
                || ($stock->status->value === 'planned' && (int) $summary->started !== 0)
                || ($stock->status->value === 'in_progress' && ((int) $summary->started === 0 || $summary->manufactured === $summary->allocated))) {
                $this->routes->invalid('The Stock is cancelled or the allocation is inconsistent.');
            }

            foreach ($items as $item) {
                $item->outside_worker_id = $worker;
            }
            $evidence = $this->custody->evidence($items);
            $now = CarbonImmutable::now();
            $scheduledToday = $assignment->schedule_date === $now->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString();
            if (! $scheduledToday) {
                $this->routes->invalid('The current business day no longer matches this journey.');
            }
            abort_if($dispatch && $this->workforce->currentZone($actor, $now->setTimezone(Stock::BUSINESS_TIMEZONE))['zoneId'] !== $zone, 403);
            foreach ($items as $item) {
                $state = $evidence[$item->item_id];
                $eligible = $dispatch ? $state['holder'] === null && $state['dispatchedAt'] === null
                    : $state['holder'] === $actor && $state['dispatchAssignment'] === $assignmentId && $state['deliveredAt'] === null;
                if ($item->status !== 'planned' || (int) $item->progress_percent !== 0 || $item->completed_at !== null
                    || $item->verified_at !== null || $item->verified_by !== null || $item->monthly_earning_id !== null
                    || ! $eligible || $state['state'] === 'needs_review' || $state['hasUnscopedTransfer']
                    || ($state['latestTransferAt'] !== null && CarbonImmutable::parse($state['latestTransferAt'])->greaterThanOrEqualTo($now))) {
                    $this->routes->invalid('One or more nets are ineligible or have conflicting custody. Refresh before retrying.');
                }
            }
            $handovers = DB::table('iomdms.stock_handovers');
            $created = $handovers->insertOrIgnore([
                'handover_id' => $submission, 'stock_id' => $stockId, 'route_assignment_id' => $assignmentId, 'route_stop_visit_id' => $visitId,
                'from_user_id' => $actor, 'to_user_id' => $recipient, 'type' => $type, 'status' => $status, 'handover_date' => $this->time($now),
            ]);
            if ($created === 0) {
                return $this->replay($handovers->where('handover_id', $submission)->firstOrFail(), $actor, $payload);
            }
            DB::table('iomdms.stock_handover_items')->insert(array_map(
                fn (string $id, string $outcome) => ['handover_id' => $submission, 'stock_item_id' => $id, 'outcome' => $outcome],
                array_keys($outcomes), array_values($outcomes),
            ));
            $this->audit($actor, 'stock_handover', $submission, 'stock_'.$type, $now, [], $payload + ['status' => $status, 'worker' => $worker]);

            return ['id' => $submission, 'status' => $status, 'saved' => true];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: string, status: string, saved: bool}
     */
    private function replay(stdClass $prior, string $actor, array $payload): array
    {
        abort_unless($prior->from_user_id === $actor, 404);
        $audit = $this->auditQuery('stock_handover', $prior->handover_id, 'stock_'.$prior->type)->first();
        $record = $audit === null ? [] : json_decode($audit->new_values, true, flags: JSON_THROW_ON_ERROR);
        if (isset($record['outcomes'])) {
            ksort($record['outcomes']);
        }
        if ($audit?->actor_user_id !== $actor || array_replace($payload, array_intersect_key($record, $payload)) !== $payload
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
