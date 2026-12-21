<?php

namespace App\Distribution;

use App\Models\Stock;
use Carbon\CarbonImmutable;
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
            && ($event->started_at === null || ($event->assignment_status !== 'scheduled' && CarbonImmutable::parse($event->started_at)->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString() === $event->schedule_date))
            && ($event->assignment_status !== 'scheduled' || $event->finished_at === null)
            && ($event->finished_at === null || $time->lessThanOrEqualTo(CarbonImmutable::parse($event->finished_at)));
    }

    public static function canIssue(stdClass $assignment, string $today): bool
    {
        return $assignment->route_status === 'approved' && $assignment->status === 'scheduled'
            && $assignment->started_at === null && $assignment->finished_at === null && $assignment->schedule_date >= $today
            && $assignment->owner_delivery_staff_id === $assignment->delivery_staff_id && $assignment->vehicle_status === 'available'
            && $assignment->driver_zone_id === $assignment->zone_id;
    }
}
