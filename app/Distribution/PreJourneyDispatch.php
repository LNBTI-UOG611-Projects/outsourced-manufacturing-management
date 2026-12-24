<?php

namespace App\Distribution;

use App\BusinessClock;
use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final class PreJourneyDispatch
{
    /** @param array<string, mixed> $facts */
    public static function matchesEvent(stdClass $event, array $facts): bool
    {
        if (($facts['phase'] ?? null) !== 'pre_journey' || ($facts['operation'] ?? null) !== 'dispatch'
            || $event->type !== 'company_to_driver' || $event->route_stop_visit_id !== null
            || $event->route_status !== 'approved' || ! in_array($event->assignment_status, ['scheduled', 'in_progress', 'completed'], true)
            || $event->sender_role !== 'supervisor' || $event->recipient_role !== 'delivery_staff'
            || $event->to_user_id !== $event->delivery_staff_id
            || ($facts['route'] ?? null) !== $event->route_id || ($facts['zone'] ?? null) !== $event->zone_id
            || ($facts['schedule_date'] ?? null) !== $event->schedule_date) {
            return false;
        }
        $time = CarbonImmutable::parse($event->handover_date);

        return $time->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString() <= $event->schedule_date
            && ($event->started_at === null ? $event->assignment_status === 'scheduled' : $time->lessThanOrEqualTo(CarbonImmutable::parse($event->started_at)))
            && ($event->started_at === null || ($event->assignment_status !== 'scheduled' && app(BusinessClock::class)->startDateMatches($event->route_assignment_id, $event->schedule_date, $event->started_at)))
            && ($event->assignment_status !== 'scheduled' || $event->finished_at === null)
            && ($event->finished_at === null || $time->lessThanOrEqualTo(CarbonImmutable::parse($event->finished_at)));
    }

    public static function hasInitialOffers(string $assignment): bool
    {
        return DB::table('iomdms.stock_handovers as h')->join('iomdms.audit_logs as offered', 'offered.entity_id', '=', 'h.handover_id')
            ->where('h.route_assignment_id', $assignment)->where('h.type', 'company_to_driver')->where('h.protocol_version', 1)
            ->where('offered.entity_type', 'stock_handover')->where('offered.action', 'stock_handover.offered')->where('offered.new_values->phase', 'pre_journey')->exists();
    }

    public static function canIssue(stdClass $assignment, string $today): bool
    {
        return $assignment->route_status === 'approved' && $assignment->status === 'scheduled'
            && $assignment->started_at === null && $assignment->finished_at === null && $assignment->schedule_date >= $today
            && $assignment->owner_delivery_staff_id === $assignment->delivery_staff_id && $assignment->vehicle_status === 'available'
            && $assignment->driver_zone_id === $assignment->zone_id;
    }
}
