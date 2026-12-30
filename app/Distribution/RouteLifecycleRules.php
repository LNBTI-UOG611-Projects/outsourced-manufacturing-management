<?php

namespace App\Distribution;

use Illuminate\Validation\ValidationException;
use stdClass;

final class RouteLifecycleRules
{
    public const PROTECTED_FIELDS = ['started_at', 'finished_at', 'actual_dist_km', 'payable_dist_km', 'dist_confirmed_at', 'dist_confirmed_by'];

    public const DEPENDENT_TABLES = ['route_stop_visits', 'stock_handovers', 'location_updates', 'driver_earnings'];

    public static function stockReadyForApproval(string $status, int $quantity, int $items, int $matchingItems): bool
    {
        return $status === 'nets_assigned' && $quantity > 0 && $items === $quantity && $matchingItems === $quantity;
    }

    /** @param array<int, stdClass> $assignments */
    public static function authorizeStructuralEdit(string $status, array $assignments, bool $dependencies): void
    {
        if ($status !== 'proposed' || $dependencies) {
            throw ValidationException::withMessages(['route' => 'Only Proposed routes without journey activity, custody or receipt history can be edited.']);
        }
        foreach ($assignments as $assignment) {
            if ($assignment->status !== 'scheduled' || ($assignment->driver_agreement_id ?? null) !== null) {
                throw ValidationException::withMessages(['route' => 'Started, completed, cancelled or agreement-protected journeys cannot be edited.']);
            }
            foreach (self::PROTECTED_FIELDS as $field) {
                if (($assignment->$field ?? null) !== null) {
                    throw ValidationException::withMessages(['route' => 'Journey execution or confirmed distance history prevents editing.']);
                }
            }
        }
    }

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
