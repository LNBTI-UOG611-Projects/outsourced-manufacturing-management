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
        if ($itemIds === []) {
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
            ->whereIn('line.stock_item_id', $itemIds)
            ->orderBy('h.handover_date')->orderBy('h.handover_id')
            ->get([
                'line.stock_item_id', 'line.outcome', 'h.stock_id', 'h.type', 'h.status',
                'h.from_user_id', 'h.to_user_id', 'h.handover_date', 'h.route_assignment_id',
                'a.delivery_staff_id', 'a.schedule_date', 'a.started_at', 'a.finished_at',
                'a.status as assignment_status', 'r.status as route_status',
                'sender.role as sender_role', 'recipient.role as recipient_role',
                'v.route_assignment_id as visit_assignment_id', 'v.status as visit_status',
                'v.arrived_at', 'v.departed_at', 's.outside_worker_id as stop_worker_id',
            ])->groupBy('stock_item_id');

        $result = [];
        $now = CarbonImmutable::now();
        $unscopedOutbound = DB::table('iomdms.stock_handovers as h')->where('h.stock_id', $stockId)
            ->whereIn('h.type', ['worker_to_driver', 'driver_to_company'])->whereIn('h.status', ['completed', 'partial'])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('iomdms.stock_handover_items as line')
                ->whereColumn('line.handover_id', 'h.handover_id'))
            ->max('handover_date');
        foreach ($itemIds as $id) {
            $holder = null;
            $delivered = false;
            $lastTransfer = null;
            $result[$id] = 'awaiting_delivery';
            foreach ($events->get($id, []) as $event) {
                $time = CarbonImmutable::parse($event->handover_date);
                if ($event->stock_id !== $stockId || ! $this->consistent($event, $workerId)) {
                    $result[$id] = 'needs_review';
                    break;
                }
                if ($event->outcome === 'not_transferred') {
                    continue;
                }
                if ($event->status === 'failed' || $time->greaterThan($now) || ($lastTransfer !== null && $time->equalTo($lastTransfer))
                    || ($holder !== null && $holder !== $event->from_user_id)
                    || ($holder === null && ! in_array($event->type, ['company_to_driver', 'driver_to_worker'], true))) {
                    $result[$id] = 'needs_review';
                    break;
                }
                $lastTransfer = $time;
                $holder = $event->to_user_id;
                $delivered = $delivered || $event->type === 'driver_to_worker';
                $result[$id] = $holder === $workerId ? 'with_worker' : ($delivered ? 'transferred_away' : 'awaiting_delivery');
            }
            if ($result[$id] === 'with_worker' && $lastTransfer !== null && $unscopedOutbound !== null
                && CarbonImmutable::parse($unscopedOutbound)->greaterThanOrEqualTo($lastTransfer)) {
                $result[$id] = 'needs_review';
            }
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
            'company_to_driver' => $toDriver && in_array($event->sender_role, [UserRole::Admin->value, UserRole::Manager->value], true),
            'driver_to_company' => $fromDriver && in_array($event->recipient_role, [UserRole::Admin->value, UserRole::Manager->value], true),
            default => false,
        };
    }
}
