<?php

namespace App\Distribution;

use App\Actions\StaffOnboarding;
use App\Models\Stock;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class RouteExecution
{
    public function activeStaff(string $id, UserRole $role, bool $lock = false): bool
    {
        $profile = match ($role) {
            UserRole::Driver => 'delivery_staff',
            UserRole::Manager => 'managers',
            default => 'supervisors',
        };
        $query = DB::table('iomdms.'.$profile.' as p')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'p.user_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'p.user_id')
            ->where('p.user_id', $id)->where('account.role', $role->value)
            ->where('account.account_status', 'active')->whereNotNull('account.email_verified_at')
            ->whereRaw(StaffOnboarding::completedStatusSql())->whereNotNull('account.password_set_at');
        if ($lock) {
            $query->lock('FOR SHARE OF p, staff, account');
        }

        return $query->first(['p.user_id']) !== null;
    }

    /** @return array{assignment: stdClass, stops: Collection<int, stdClass>} */
    public function lockedJourney(string $assignmentId, ?string $driver, CarbonImmutable $now, bool $historical = false, ?string $zone = null): array
    {
        $assignments = DB::table('iomdms.route_assignments')->where('assign_id', $assignmentId);
        $candidate = (clone $assignments)->firstOrFail();
        abort_if($driver !== null && $candidate->delivery_staff_id !== $driver, 404);

        $this->lockDriver($candidate->delivery_staff_id);
        $route = DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->lockForUpdate()->firstOrFail();
        $assignment = $assignments->lockForUpdate()->firstOrFail();
        abort_unless($assignment->delivery_staff_id === $candidate->delivery_staff_id && $assignment->route_id === $candidate->route_id, 409);
        abort_if($zone !== null && $route->zone_id !== $zone, 404);
        abort_unless($this->activeStaff($assignment->delivery_staff_id, UserRole::Driver, lock: true), 403);
        if ($historical) {
            $stops = $this->stops($assignmentId, $route->route_id)->get();
            abort_if($zone !== null && $stops->contains(fn (stdClass $stop) => $stop->zone_id !== $zone), 404);

            return compact('assignment', 'stops');
        }
        $vehicle = DB::table('iomdms.vehicles')->where('vehicle_id', $assignment->vehicle_id)->sharedLock()->firstOrFail();
        $other = DB::table('iomdms.route_assignments')->where('delivery_staff_id', $assignment->delivery_staff_id)
            ->where('status', 'in_progress')->where('assign_id', '<>', $assignmentId)->exists();
        $otherVisit = DB::table('iomdms.route_stop_visits as visit')
            ->join('iomdms.route_assignments as journey', 'journey.assign_id', '=', 'visit.route_assignment_id')
            ->where('journey.delivery_staff_id', $assignment->delivery_staff_id)
            ->where('journey.assign_id', '<>', $assignmentId)->where('visit.status', 'arrived')->exists();
        if ($route->status !== 'approved' || $assignment->status !== 'in_progress' || $assignment->finished_at !== null
            || $assignment->schedule_date !== $now->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString()
            || $assignment->started_at === null || CarbonImmutable::parse($assignment->started_at)->greaterThan($now)
            || CarbonImmutable::parse($assignment->started_at)->setTimezone(Stock::BUSINESS_TIMEZONE)->toDateString() !== $assignment->schedule_date
            || $vehicle->owner_delivery_staff_id !== $assignment->delivery_staff_id || $other || $otherVisit) {
            $this->invalid('A valid active journey and assigned vehicle are required.');
        }
        DB::table('iomdms.route_stops')->where('route_id', $route->route_id)->orderBy('stop_id')->lockForUpdate()->get(['stop_id']);
        DB::table('iomdms.route_stop_visits')->where('route_assignment_id', $assignmentId)->orderBy('visit_id')->lockForUpdate()->get(['visit_id']);
        $stops = $this->stops($assignmentId, $route->route_id)->get();
        abort_if($zone !== null && $stops->contains(fn (stdClass $stop) => $stop->zone_id !== $zone), 404);
        if ($stops->isEmpty() || $stops->contains(fn (stdClass $stop) => $stop->stop_sequence === null || $stop->zone_id !== $route->zone_id)
            || $stops->pluck('stop_sequence')->unique()->count() !== $stops->count()
            || $stops->where('status', 'arrived')->count() > 1) {
            $this->invalid('The approved stop order or visit state needs review.');
        }
        $first = $this->next($stops);
        $active = $stops->firstWhere('status', 'arrived');
        if (($active && $first?->stop_id !== $active->stop_id)
            || $stops->contains(fn (stdClass $stop) => $first !== null && $stop->stop_sequence > $first->stop_sequence && $stop->status !== 'pending')
            || $stops->contains(fn (stdClass $stop) => ($stop->arrived_at !== null
                && (CarbonImmutable::parse($stop->arrived_at)->lessThan(CarbonImmutable::parse($assignment->started_at))
                    || CarbonImmutable::parse($stop->arrived_at)->greaterThan($now)))
                || ($stop->departed_at !== null && CarbonImmutable::parse($stop->departed_at)->greaterThan($now)))) {
            $this->invalid('The saved visits conflict with the approved stop sequence or journey time.');
        }
        $previousDeparture = null;
        foreach ($stops as $stop) {
            if ($stop->arrived_at !== null && $previousDeparture !== null
                && CarbonImmutable::parse($stop->arrived_at)->lessThan($previousDeparture)) {
                $this->invalid('The recorded visits overlap.');
            }
            if ($stop->departed_at !== null) {
                $previousDeparture = CarbonImmutable::parse($stop->departed_at);
            }
        }

        return compact('assignment', 'stops');
    }

    public function lockDriver(string $driver): void
    {
        DB::table('iomdms.delivery_staff')->where('user_id', $driver)->lock('FOR NO KEY UPDATE')->firstOrFail();
    }

    public function stops(string $assignment, string $route): Builder
    {
        return DB::table('iomdms.route_stops as stop')
            ->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.route_stop_visits as visit', function ($join) use ($assignment) {
                $join->on('visit.route_stop_id', '=', 'stop.stop_id')->where('visit.route_assignment_id', $assignment);
            })->where('stop.route_id', $route)->orderBy('stop.stop_sequence')->orderBy('stop.stop_id')
            ->select('stop.stop_id', 'stop.stop_sequence', 'stop.outside_worker_id', 'worker.zone_id', 'account.name as worker_name',
                'visit.visit_id', 'visit.arrived_at', 'visit.departed_at')
            ->selectRaw("coalesce(visit.status, 'pending') as status");
    }

    /** @param Collection<int, stdClass> $stops */
    public function next(Collection $stops): ?stdClass
    {
        return $stops->first(fn (stdClass $stop) => in_array($stop->status, ['pending', 'arrived'], true));
    }

    public function invalid(string $reason): never
    {
        throw ValidationException::withMessages(['operation' => $reason]);
    }
}
