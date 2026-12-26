<?php

namespace App\Manufacturing;

use App\BusinessClock;
use App\Distribution\PreJourneyDispatch;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class WorkerItemCustody
{
    /**
     * Interpret the full item-level custody history in event order.
     *
     * @param  list<string>  $itemIds
     * @return array<string, 'awaiting_delivery'|'with_worker'|'transferred_away'|'needs_review'>
     */
    public function states(string $workerId, string $stockId, array $itemIds): array
    {
        $items = DB::table('iomdms.stock_items')->whereIn('item_id', $itemIds)
            ->get(['item_id', 'completed_at'])->map(fn (stdClass $item) => (object) [
                ...(array) $item, 'stock_id' => $stockId, 'outside_worker_id' => $workerId,
            ]);

        return array_map(fn (array $evidence) => $evidence['worker_state'], $this->evidence($items));
    }

    /**
     * @param  iterable<stdClass>  $items  Item id, parent id, worker id and completion timestamp.
     * @return array<string, array{state: string, worker_state: 'awaiting_delivery'|'with_worker'|'transferred_away'|'needs_review', deliveredAt: ?string, collectedAt: ?string, returnedAt: ?string, holder: ?string, dispatchAssignment: ?string, dispatchedAt: ?string, latestTransferAt: ?string, deliveryVisitStatus: ?string, hasUnscopedTransfer: bool, holderKind: ?string, holdingAssignment: ?string, dispatchClass: ?string, collectionClass: ?string, receiptClass: ?string, qualifiedReceipt: bool, collectionConfirmed: bool, companyReceiptConfirmed: bool, collectionSnapshot: ?array<string, mixed>, receiptSnapshot: ?array<string, mixed>, dispatchSnapshot: ?array<string, mixed>, latestCollectionOutcome: ?string}>
     */
    public function evidence(iterable $items): array
    {
        $items = collect($items);
        if ($items->isEmpty()) {
            return [];
        }

        $events = $this->eventQuery()->whereIn('line.stock_item_id', $items->pluck('item_id'))->get()->groupBy('stock_item_id');

        $result = [];
        $now = CarbonImmutable::now();
        $unscopedOutbound = DB::table('iomdms.stock_handovers as h')->whereIn('h.stock_id', $items->pluck('stock_id')->unique())
            ->whereIn('h.status', ['completed', 'partial'])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('iomdms.stock_handover_items as line')
                ->whereColumn('line.handover_id', 'h.handover_id'))
            ->groupBy('h.stock_id')->selectRaw("h.stock_id, max(h.handover_date) FILTER (WHERE h.type IN ('worker_to_driver', 'driver_to_company')) as latest, count(*) as unscoped")
            ->get()->keyBy('stock_id');
        foreach ($items as $item) {
            $id = $item->item_id;
            $workerId = $item->outside_worker_id;
            $holder = null;
            $lastTransfer = null;
            $holderKind = $holdingAssignment = $dispatchClass = $collectionClass = $receiptClass = null;
            $dispatchSnapshot = $collectionSnapshot = $receiptSnapshot = null;
            $qualifiedReceipt = false;
            $collectionConfirmed = $companyReceiptConfirmed = false;
            $latestCollectionOutcome = null;
            $dispatchedAt = $dispatchAssignment = $deliveryVisitStatus = null;
            $workerState = 'awaiting_delivery';
            $invalidChain = false;
            $deliveredAt = $collectedAt = $returnedAt = null;
            foreach ($events->get($id, []) as $event) {
                $time = CarbonImmutable::parse($event->handover_date);
                if ($event->stock_id !== $item->stock_id || ! $this->consistent($event, $workerId)) {
                    $workerState = 'needs_review';
                    break;
                }
                $facts = $this->facts($event);
                $operation = $facts['operation'] ?? null;
                $snapshot = $facts['snapshots'][$id] ?? null;
                if ($this->recordNeedsReview($event, $facts, $workerId, $time, $snapshot)) {
                    $workerState = 'needs_review';
                    break;
                }
                if ($event->type === 'worker_to_driver') {
                    $latestCollectionOutcome = $event->outcome;
                }
                if ($event->outcome === 'not_transferred') {
                    continue;
                }
                if ($event->status === 'failed' || $time->greaterThan($now) || ($lastTransfer !== null && $time->equalTo($lastTransfer))
                    || ($holder !== null && $holder !== $event->from_user_id
                        && ! ($holderKind === 'company' && $event->type === 'company_to_driver'))
                    || ($holder === null && ! in_array($event->type, ['company_to_driver', 'driver_to_worker'], true))) {
                    $workerState = 'needs_review';
                    break;
                }
                $lastTransfer = $time;
                $holder = $event->to_user_id;
                if ($event->type === 'driver_to_worker') {
                    if ($operation !== null && ($holderKind !== 'driver' || $dispatchAssignment !== $event->route_assignment_id
                        || ($dispatchSnapshot !== null && ! HandoverManufacturing::same($dispatchSnapshot, $snapshot)))) {
                        $workerState = 'needs_review';
                        break;
                    }
                    $holderKind = 'worker';
                    $holdingAssignment = null;
                    $deliveredAt = $event->handover_date;
                    $deliveryVisitStatus = $event->visit_status;
                    $collectedAt = $returnedAt = $latestCollectionOutcome = null;
                    $collectionConfirmed = $companyReceiptConfirmed = false;
                } elseif ($event->type === 'worker_to_driver') {
                    $holderKind = 'driver';
                    $holdingAssignment = $event->route_assignment_id;
                    $collectionSnapshot = $snapshot;
                    $collectionClass = $snapshot['classification'] ?? 'legacy_completed';
                    $invalidChain = $invalidChain || $deliveredAt === null || ($snapshot === null && ! HandoverManufacturing::completedBy($item->completed_at, $time));
                    $completion = $snapshot === null ? $item->completed_at : $snapshot['completed_at'];
                    if (! $invalidChain && $completion !== null && CarbonImmutable::parse($completion)->lessThan(CarbonImmutable::parse($deliveredAt))) {
                        $invalidChain = true;
                    }
                    $collectedAt = $event->handover_date;
                    $returnedAt = null;
                    $collectionConfirmed = $this->receiverConfirmedTransfer($event, $facts, $workerId, $time, $snapshot);
                    $companyReceiptConfirmed = false;
                } elseif ($event->type === 'driver_to_company') {
                    $receiptClass = $snapshot['classification'] ?? 'legacy_completed';
                    $expected = match ($collectionClass) {
                        'completed_manufacturing' => 'completed_manufacturing',
                        'incomplete_manufacturing' => 'incomplete_manufacturing',
                        default => $collectedAt === null && $deliveredAt === null && $dispatchedAt !== null
                            ? ($dispatchClass === 'incomplete_continuation' ? 'undelivered_continuation' : 'unused_stock') : null,
                    };
                    $invalidChain = $invalidChain || ($snapshot !== null
                        ? ($holderKind !== 'driver' || $holdingAssignment !== $event->route_assignment_id || $expected !== $receiptClass
                            || (($previous = $collectionSnapshot ?? $dispatchSnapshot) !== null && ! HandoverManufacturing::same($previous, $snapshot)))
                        : ($collectedAt === null || $collectionClass !== 'legacy_completed'
                            || ($event->recipient_role === UserRole::Admin->value && $event->receiving_admin_id === null)
                            || ($event->recipient_role === UserRole::Manager->value && $event->receiving_manager_id === null)));
                    $qualifiedReceipt = ! $invalidChain && in_array($receiptClass, ['completed_manufacturing', 'legacy_completed'], true)
                        && ($snapshot === null || HandoverManufacturing::sameTime($snapshot['completed_at'], $item->completed_at));
                    $receiptSnapshot = $snapshot;
                    $holderKind = 'company';
                    $holdingAssignment = null;
                    $returnedAt = $event->handover_date;
                    $companyReceiptConfirmed = $this->receiverConfirmedTransfer($event, $facts, $workerId, $time, $snapshot);
                } elseif ($event->type === 'company_to_driver') {
                    if ($snapshot !== null) {
                        $newClass = $snapshot['classification'];
                        $expected = match ($receiptClass) {
                            'incomplete_manufacturing', 'undelivered_continuation' => 'incomplete_continuation',
                            'unused_stock' => 'unused_redispatch',
                            null => $holderKind === null ? 'initial_dispatch' : null,
                            default => null,
                        };
                        if ($newClass !== $expected || ($receiptSnapshot !== null && ! HandoverManufacturing::same($receiptSnapshot, $snapshot))) {
                            $workerState = 'needs_review';
                            break;
                        }
                    }
                    $holderKind = 'driver';
                    $holdingAssignment = $dispatchAssignment = $event->route_assignment_id;
                    $dispatchedAt = $event->handover_date;
                    $dispatchSnapshot = $snapshot;
                    $dispatchClass = $snapshot['classification'] ?? 'initial_dispatch';
                    $deliveredAt = $deliveryVisitStatus = $collectedAt = $returnedAt = null;
                    $collectionClass = $receiptClass = $collectionSnapshot = $receiptSnapshot = null;
                    $qualifiedReceipt = false;
                    $collectionConfirmed = $companyReceiptConfirmed = false;
                }
                $workerState = $holder === $workerId ? 'with_worker' : ($deliveredAt !== null ? 'transferred_away' : 'awaiting_delivery');
            }
            $unscoped = $unscopedOutbound->get($item->stock_id);
            $latest = $unscoped?->latest;
            if ($latest !== null && ($deliveredAt === null || CarbonImmutable::parse($latest)->greaterThanOrEqualTo(CarbonImmutable::parse($deliveredAt)))) {
                $invalidChain = true;
            }
            if ($latest !== null && ($lastTransfer === null || CarbonImmutable::parse($latest)->greaterThanOrEqualTo($lastTransfer))) {
                if ($workerState === 'with_worker') {
                    $workerState = 'needs_review';
                }
            }
            if ($invalidChain && $workerState === 'with_worker') {
                $workerState = 'needs_review';
            }
            $state = match (true) {
                $invalidChain || $workerState === 'needs_review' => 'needs_review',
                $returnedAt !== null => 'returned_to_company',
                $collectedAt !== null => 'with_driver',
                $workerState === 'transferred_away' => 'awaiting_delivery',
                default => $workerState,
            };
            $qualifiedReceipt = $qualifiedReceipt && $state === 'returned_to_company';
            $result[$id] = compact('state', 'deliveredAt', 'collectedAt', 'returnedAt', 'holder', 'dispatchAssignment', 'dispatchedAt', 'deliveryVisitStatus',
                'holderKind', 'holdingAssignment', 'dispatchClass', 'collectionClass', 'receiptClass', 'qualifiedReceipt', 'collectionConfirmed', 'companyReceiptConfirmed', 'collectionSnapshot', 'receiptSnapshot', 'dispatchSnapshot', 'latestCollectionOutcome')
                + ['worker_state' => $workerState, 'latestTransferAt' => $lastTransfer?->format('Y-m-d H:i:s.uP'), 'hasUnscopedTransfer' => $unscoped !== null];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function timeline(stdClass $item, ?string $dispatchedAt): array
    {
        return $this->eventQuery()->where('line.stock_item_id', $item->item_id)->where('h.stock_id', $item->stock_id)
            ->paginate(20, pageName: 'transfer_page')->withQueryString()
            ->through(function (stdClass $event) use ($item, $dispatchedAt): array {
                $time = CarbonImmutable::parse($event->handover_date);
                $valid = $this->consistent($event, $item->outside_worker_id) && $time->lessThanOrEqualTo(CarbonImmutable::now())
                    && ! ($event->status === 'failed' && $event->outcome === 'transferred');
                $facts = $this->facts($event);
                $operation = $facts['operation'] ?? null;
                $snapshot = $facts['snapshots'][$item->item_id] ?? null;
                $review = ! $valid || $this->recordNeedsReview($event, $facts, $item->outside_worker_id, $time, $snapshot);
                $structured = ! $review && $operation !== null;
                $legacyAudit = ! $review && ! $structured && $this->validAuditContext($event, $facts, $item->outside_worker_id, $event->from_user_id);
                $reason = $facts['reason'] ?? null;

                return [
                    'id' => $event->handover_id, 'at' => $event->handover_date, 'direction' => $event->type,
                    'outcome' => $event->outcome, 'handover_status' => $event->status,
                    'sender' => $valid ? $event->sender_name : null, 'recipient' => $valid ? $event->recipient_name : null,
                    'actor' => $structured || $legacyAudit ? ($event->receiver_confirmed_by !== null || in_array($operation, ['collection', 'receipt'], true) ? $event->recipient_name : $event->sender_name) : null,
                    'offered_at' => $event->offered_at, 'receiver_verified_at' => $event->receiver_confirmed_at,
                    'missing' => $event->verification_required && $event->outcome === 'not_transferred',
                    'route' => $valid ? $event->route_name : null, 'driver' => $valid ? $event->driver_name : null,
                    'assignment' => $valid ? $event->route_assignment_id : null, 'visit' => $valid ? $event->route_stop_visit_id : null,
                    'operation' => $structured ? $operation : null, 'snapshot' => $structured ? $snapshot : null,
                    'reason' => ($structured || $legacyAudit) && is_string($reason) && mb_strlen($reason) <= 2000 ? $reason : null,
                    'evidence' => $review ? 'needs_review' : ($structured ? 'recorded' : 'legacy'),
                    'current_cycle' => $dispatchedAt === null || $time->greaterThanOrEqualTo(CarbonImmutable::parse($dispatchedAt)),
                ];
            })->toArray();
    }

    private function eventQuery(): Builder
    {
        return DB::table('iomdms.stock_handover_items as line')
            ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
            ->whereIn('h.status', ['completed', 'partial', 'failed'])
            ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.system_users as sender', 'sender.user_id', '=', 'h.from_user_id')
            ->join('iomdms.system_users as recipient', 'recipient.user_id', '=', 'h.to_user_id')
            ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'a.delivery_staff_id')
            ->leftJoin('iomdms.route_stop_visits as v', 'v.visit_id', '=', 'h.route_stop_visit_id')
            ->leftJoin('iomdms.route_stops as s', 's.stop_id', '=', 'v.route_stop_id')
            ->leftJoin('iomdms.managers as receiving_manager', 'receiving_manager.user_id', '=', 'h.to_user_id')
            ->leftJoin('iomdms.admins as receiving_admin', 'receiving_admin.user_id', '=', 'h.to_user_id')
            ->leftJoinLateral(DB::table('iomdms.audit_logs as evidence')->whereColumn('evidence.entity_id', 'h.handover_id')
                ->where('evidence.entity_type', 'stock_handover')->whereRaw("evidence.action = 'stock_' || h.type")
                ->selectRaw('evidence.new_values AS facts, evidence.actor_user_id AS actor, evidence.timestamp AS recorded, count(*) over () AS matches')
                ->orderBy('evidence.audit_id')->limit(1), 'audit')
            ->orderBy('h.handover_date')->orderBy('h.handover_id')
            ->select([
                'line.stock_item_id', 'line.outcome', 'h.stock_id', 'h.type', 'h.status', 'h.route_stop_visit_id',
                'h.protocol_version', 'h.receiver_confirmed_by', 'h.receiver_confirmed_at', 'h.offered_at',
                'line.verified_by', 'line.verified_at', 'line.verification_required',
                'h.from_user_id', 'h.to_user_id', 'h.handover_date', 'h.route_assignment_id',
                'a.delivery_staff_id', 'a.schedule_date', 'a.started_at', 'a.finished_at', 'a.route_id', 'r.zone_id',
                'a.status as assignment_status', 'r.status as route_status',
                'sender.role as sender_role', 'recipient.role as recipient_role',
                'receiving_manager.user_id as receiving_manager_id', 'receiving_admin.user_id as receiving_admin_id',
                'v.route_assignment_id as visit_assignment_id', 'v.status as visit_status',
                'v.arrived_at', 'v.departed_at', 's.outside_worker_id as stop_worker_id',
                'h.handover_id', 'r.route_name', 'driver.name as driver_name', 'sender.name as sender_name', 'recipient.name as recipient_name',
                'audit.facts', 'audit.actor', 'audit.recorded', 'audit.matches',
            ]);
    }

    /** @return array<string, mixed> */
    private function facts(stdClass $event): array
    {
        $decoded = $event->facts === null ? [] : json_decode($event->facts, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /** Existing receiver-authenticated collection/receipt audits and native receiver verification are evidence, not offers. */
    /** @param array<string, mixed> $facts */
    private function receiverConfirmedTransfer(stdClass $event, array $facts, string $worker, CarbonImmutable $time, mixed $snapshot): bool
    {
        if ($event->outcome !== 'transferred' || ! in_array($event->status, ['completed', 'partial'], true)) {
            return false;
        }
        if (in_array((int) $event->protocol_version, [1, 2, 3], true) && $event->receiver_confirmed_by === $event->to_user_id
            && $event->verification_required && $event->verified_by === $event->to_user_id
            && HandoverManufacturing::sameTime($event->receiver_confirmed_at, $event->handover_date)
            && HandoverManufacturing::sameTime($event->verified_at, $event->handover_date)) {
            return true;
        }

        return in_array($facts['operation'] ?? null, ['collection', 'receipt'], true)
            && $this->validRecordedEvidence($event, $facts, $worker, $time, $snapshot);
    }

    /** @param array<string, mixed> $facts */
    private function recordNeedsReview(stdClass $event, array $facts, string $worker, CarbonImmutable $time, mixed $snapshot): bool
    {
        $operation = $facts['operation'] ?? null;

        return (int) $event->matches > 1 || ($event->facts !== null && $facts === [])
            || ($operation === null && array_key_exists('snapshots', $facts))
            || ($operation !== null && ! $this->validRecordedEvidence($event, $facts, $worker, $time, $snapshot))
            || ($event->type === 'driver_to_company' && $event->recipient_role === UserRole::Supervisor->value && $operation !== 'receipt');
    }

    private function consistent(stdClass $event, string $workerId): bool
    {
        $time = CarbonImmutable::parse($event->handover_date);
        $facts = $this->facts($event);
        $preJourney = PreJourneyDispatch::matchesEvent($event, $facts)
            && $this->validRecordedEvidence($event, $facts, $workerId, $time, $facts['snapshots'][$event->stock_item_id] ?? null);
        if (($facts['phase'] ?? null) === 'pre_journey' && ! $preJourney) {
            return false;
        }
        if ((! $preJourney && ($event->route_status !== 'approved' || ! in_array($event->assignment_status, ['in_progress', 'completed'], true)
            || $event->started_at === null || $time->lessThan(CarbonImmutable::parse($event->started_at))
            || ($event->finished_at !== null && $time->greaterThan(CarbonImmutable::parse($event->finished_at)))
            || ($time->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString() !== $event->schedule_date
                && ! (app(BusinessClock::class)->state()['enabled'] && ($event->assignment_status === 'completed' || app(BusinessClock::class)->today()->toDateString() === $event->schedule_date)
                    && app(BusinessClock::class)->startDateMatches($event->route_assignment_id, $event->schedule_date, $event->started_at)))))
            || ($event->status === 'completed' && $event->outcome !== 'transferred')) {
            return false;
        }

        $driver = $event->delivery_staff_id;
        $fromDriver = $event->from_user_id === $driver && $event->sender_role === UserRole::Driver->value;
        $toDriver = $event->to_user_id === $driver && $event->recipient_role === UserRole::Driver->value;
        $workerVisit = $event->visit_assignment_id === $event->route_assignment_id && $event->stop_worker_id === $workerId
            && in_array($event->visit_status, ['arrived', 'completed'], true) && $event->arrived_at !== null
            && $time->greaterThanOrEqualTo(CarbonImmutable::parse($event->arrived_at))
            && ($event->departed_at === null || $time->lessThanOrEqualTo(CarbonImmutable::parse($event->departed_at)));

        return match ($event->type) {
            'driver_to_worker' => $workerVisit && $fromDriver && $event->to_user_id === $workerId && $event->recipient_role === UserRole::Worker->value,
            'worker_to_driver' => $workerVisit && $toDriver && $event->from_user_id === $workerId && $event->sender_role === UserRole::Worker->value,
            'company_to_driver' => $toDriver && in_array($event->sender_role, [UserRole::Admin->value, UserRole::Manager->value, UserRole::Supervisor->value], true),
            'driver_to_company' => $fromDriver && in_array($event->recipient_role, [UserRole::Admin->value, UserRole::Manager->value, UserRole::Supervisor->value], true),
            default => false,
        };
    }

    /** @param array<string, mixed> $facts */
    private function validAuditContext(stdClass $event, array $facts, string $worker, string $actor): bool
    {
        return (int) $event->matches === 1 && $event->actor === $actor && HandoverManufacturing::sameTime($event->recorded, $event->handover_date)
            && ($facts['type'] ?? null) === $event->type && ($facts['stock'] ?? null) === $event->stock_id
            && ($facts['assignment'] ?? null) === $event->route_assignment_id && array_key_exists('visit', $facts) && $facts['visit'] === $event->route_stop_visit_id
            && ($facts['worker'] ?? null) === $worker && ($facts['recipient'] ?? null) === $event->to_user_id
            && ($facts['status'] ?? null) === $event->status && ($facts['outcomes'][$event->stock_item_id] ?? null) === $event->outcome;
    }

    /** @param array<string, mixed> $facts */
    private function validRecordedEvidence(stdClass $event, array $facts, string $worker, CarbonImmutable $time, mixed $snapshot): bool
    {
        $op = $facts['operation'];
        $receiverVerified = ((int) $event->protocol_version === 1 && in_array($event->type, ['company_to_driver', 'driver_to_worker'], true))
            || ((int) $event->protocol_version === 2 && $event->type === 'worker_to_driver')
            || ((int) $event->protocol_version === 3 && $event->type === 'driver_to_company');
        if ($receiverVerified && ($event->receiver_confirmed_by !== $event->to_user_id || ! $event->verification_required
            || $event->verified_by !== $event->to_user_id
            || ! HandoverManufacturing::sameTime($event->receiver_confirmed_at, $event->handover_date)
            || ! HandoverManufacturing::sameTime($event->verified_at, $event->handover_date))) {
            return false;
        }
        $actor = $receiverVerified || in_array($op, ['collection', 'receipt'], true) ? $event->to_user_id : $event->from_user_id;
        if (! $this->validAuditContext($event, $facts, $worker, $actor) || ! HandoverManufacturing::valid($snapshot, $time)) {
            return false;
        }
        $class = $snapshot['classification'];

        return match ($op) {
            'dispatch' => $event->type === 'company_to_driver' && $snapshot['status'] === 'planned' && in_array($class, ['initial_dispatch', 'unused_redispatch'], true),
            'continuation' => $event->type === 'company_to_driver' && $snapshot['status'] !== 'completed' && $class === 'incomplete_continuation',
            'delivery' => $event->type === 'driver_to_worker' && $snapshot['status'] !== 'completed' && $class === 'worker_delivery',
            'collection' => $event->type === 'worker_to_driver'
                && $class === ($snapshot['status'] === 'completed' ? 'completed_manufacturing' : 'incomplete_manufacturing'),
            'receipt' => $event->type === 'driver_to_company' && $event->recipient_role === UserRole::Supervisor->value
                && ($snapshot['status'] === 'completed' ? $class === 'completed_manufacturing' : in_array($class, ['incomplete_manufacturing', 'unused_stock', 'undelivered_continuation'], true))
                && ($class !== 'unused_stock' || $snapshot['status'] === 'planned'),
            default => false,
        };
    }
}
