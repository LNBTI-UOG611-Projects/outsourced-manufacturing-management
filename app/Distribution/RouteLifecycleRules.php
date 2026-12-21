<?php

namespace App\Distribution;

use Illuminate\Validation\ValidationException;
use stdClass;

final class RouteLifecycleRules
{
    public const PROTECTED_FIELDS = ['started_at', 'finished_at', 'actual_dist_km', 'payable_dist_km', 'dist_confirmed_at', 'dist_confirmed_by'];

    public const DEPENDENT_TABLES = ['route_stop_visits', 'stock_handovers', 'location_updates', 'driver_earnings'];

    /** @param array<int, stdClass> $assignments */
    public static function authorizeTransition(string $status, string $action, array $assignments, bool $dependencies): void
    {
        if (($action === 'approve' && $status !== 'proposed')
            || ($action === 'cancel' && $status !== 'proposed')
            || ! in_array($action, ['approve', 'cancel'], true)) {
            throw ValidationException::withMessages(['lifecycle' => 'The route status has changed. Refresh before trying again.']);
        }
        if ($dependencies) {
            throw ValidationException::withMessages(['lifecycle' => 'This route has journey activity, handovers or protected operational records and cannot be changed.']);
        }
        $scheduled = false;
        foreach ($assignments as $assignment) {
            foreach (self::PROTECTED_FIELDS as $field) {
                if (($assignment->$field ?? null) !== null) {
                    throw ValidationException::withMessages(['lifecycle' => 'A journey has started or has protected distance data. This route cannot be changed.']);
                }
            }
            if (! in_array($assignment->status, ['scheduled', 'cancelled'], true)) {
                throw ValidationException::withMessages(['lifecycle' => 'A journey has started or completed. This route cannot be changed.']);
            }
            $scheduled = $scheduled || $assignment->status === 'scheduled';
        }
        if ($action === 'approve' && ! $scheduled) {
            throw ValidationException::withMessages(['lifecycle' => 'A scheduled assignment is required before approval.']);
        }
    }
}
