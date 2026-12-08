<?php

namespace App\Manufacturing;

use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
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
     * @return array<string, array{state: string, worker_state: 'awaiting_delivery'|'with_worker'|'transferred_away'|'needs_review', deliveredAt: ?string, collectedAt: ?string, returnedAt: ?string, holder: ?string, dispatchAssignment: ?string, dispatchedAt: ?string, latestTransferAt: ?string, deliveryVisitStatus: ?string, hasUnscopedTransfer: bool}>
     */
    public function evidence(iterable $items): array
    {
        $items = collect($items);
        if ($items->isEmpty()) {
            return [];
        }

        $events = DB::table('iomdms.stock_handover_items as line')
            ->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
            ->join('iomdms.route_assignments as a', 'a.assign_id', '=', 'h.route_assignment_id')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.system_users as sender', 'sender.user_id', '=', 'h.from_user_id')
            ->join('iomdms.system_users as recipient', 'recipient.user_id', '=', 'h.to_user_id')
            ->leftJoin('iomdms.route_stop_visits as v', 'v.visit_id', '=', 'h.route_stop_visit_id')
            ->leftJoin('iomdms.route_stops as s', 's.stop_id', '=', 'v.route_stop_id')
            ->leftJoin('iomdms.managers as receiving_manager', 'receiving_manager.user_id', '=', 'h.to_user_id')
            ->leftJoin('iomdms.admins as receiving_admin', 'receiving_admin.user_id', '=', 'h.to_user_id')
            ->whereIn('line.stock_item_id', $items->pluck('item_id'))
            ->orderBy('h.handover_date')->orderBy('h.handover_id')
            ->get([
                'line.stock_item_id', 'line.outcome', 'h.stock_id', 'h.type', 'h.status',
                'h.from_user_id', 'h.to_user_id', 'h.handover_date', 'h.route_assignment_id',
                'a.delivery_staff_id', 'a.schedule_date', 'a.started_at', 'a.finished_at',
                'a.status as assignment_status', 'r.status as route_status',
                'sender.role as sender_role', 'recipient.role as recipient_role',
                'receiving_manager.user_id as receiving_manager_id', 'receiving_admin.user_id as receiving_admin_id',
                'v.route_assignment_id as visit_assignment_id', 'v.status as visit_status',
                'v.arrived_at', 'v.departed_at', 's.outside_worker_id as stop_worker_id',
            ])->groupBy('stock_item_id');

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
                if ($event->outcome === 'not_transferred') {
                    continue;
                }
                if ($event->status === 'failed' || $time->greaterThan($now) || ($lastTransfer !== null && $time->equalTo($lastTransfer))
                    || ($holder !== null && $holder !== $event->from_user_id)
                    || ($holder === null && ! in_array($event->type, ['company_to_driver', 'driver_to_worker'], true))) {
                    $workerState = 'needs_review';
                    break;
                }
                $lastTransfer = $time;
                $holder = $event->to_user_id;
                if ($event->type === 'driver_to_worker') {
                    $deliveredAt = $event->handover_date;
                    $deliveryVisitStatus = $event->visit_status;
                    $collectedAt = $returnedAt = null;
                } elseif ($event->type === 'worker_to_driver') {
                    $invalidChain = $invalidChain || $deliveredAt === null || $item->completed_at === null
                        || $time->lessThan(CarbonImmutable::parse($item->completed_at));
                    $collectedAt = $event->handover_date;
                    $returnedAt = null;
                } elseif ($event->type === 'driver_to_company') {
                    $invalidChain = $invalidChain || $collectedAt === null
                        || ($event->recipient_role === UserRole::Admin->value && $event->receiving_admin_id === null)
                        || ($event->recipient_role === UserRole::Manager->value && $event->receiving_manager_id === null);
                    $returnedAt = $event->handover_date;
                } elseif ($event->type === 'company_to_driver') {
                    if ($dispatchedAt === null) {
                        $dispatchedAt = $event->handover_date;
                        $dispatchAssignment = $event->route_assignment_id;
                    }
                    if ($returnedAt !== null) {
                        $collectedAt = $returnedAt = null;
                    }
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
            $state = match (true) {
                $invalidChain || $workerState === 'needs_review' => 'needs_review',
                $returnedAt !== null => 'returned_to_company',
                $collectedAt !== null => 'with_driver',
                $workerState === 'transferred_away' => 'awaiting_delivery',
                default => $workerState,
            };
            $result[$id] = compact('state', 'deliveredAt', 'collectedAt', 'returnedAt', 'holder', 'dispatchAssignment', 'dispatchedAt', 'deliveryVisitStatus')
                + ['worker_state' => $workerState, 'latestTransferAt' => $lastTransfer?->format('Y-m-d H:i:s.uP'), 'hasUnscopedTransfer' => $unscoped !== null];
        }

        return $result;
    }

    private function consistent(stdClass $event, string $workerId): bool
    {
        $time = CarbonImmutable::parse($event->handover_date);
        if ($event->route_status !== 'approved' || ! in_array($event->assignment_status, ['in_progress', 'completed'], true)
            || $event->started_at === null || $time->lessThan(CarbonImmutable::parse($event->started_at))
            || ($event->finished_at !== null && $time->greaterThan(CarbonImmutable::parse($event->finished_at)))
            || $time->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString() !== $event->schedule_date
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
            'driver_to_company' => $fromDriver && in_array($event->recipient_role, [UserRole::Admin->value, UserRole::Manager->value], true),
            default => false,
        };
    }
}
