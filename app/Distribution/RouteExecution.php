<?php

namespace App\Distribution;

use App\Actions\StaffOnboarding;
use App\BusinessClock;
use App\Manufacturing\WeeklyStockWorkforce;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class RouteExecution
{
    public function start(Request $request, string $id): void
    {
        app(BusinessClock::class)->assertWritable();
        DB::transaction(function () use ($request, $id): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Driver, 403);
            $this->lockDriver($actor->getKey());
            $candidate = DB::table('iomdms.route_assignments')->where('assign_id', $id)->where('delivery_staff_id', $actor->getKey())->firstOrFail();
            $route = DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->lockForUpdate()->firstOrFail();
            $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            if ($assignment->status === 'in_progress' && $assignment->started_at !== null && $assignment->finished_at === null) {
                $this->lockedJourney($id, $actor->getKey(), $now);

                return;
            }
            $vehicle = DB::table('iomdms.vehicles')->where('vehicle_id', $assignment->vehicle_id)->sharedLock()->firstOrFail();
            $profile = DB::table('iomdms.delivery_staff')->where('user_id', $actor->getKey())->firstOrFail();
            $stops = $this->stops($id, $route->route_id)->get();
            if ($route->status !== 'approved' || $assignment->status !== 'scheduled' || $assignment->started_at !== null || $assignment->finished_at !== null
                || $assignment->delivery_staff_id !== $actor->getKey() || $assignment->route_id !== $route->route_id
                || $assignment->schedule_date !== app(BusinessClock::class)->today()->toDateString()
                || $vehicle->owner_delivery_staff_id !== $actor->getKey() || $vehicle->status !== 'available' || $profile->zone_id !== $route->zone_id
                || $stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())
                || $stops->contains(fn (stdClass $stop) => $stop->zone_id !== $route->zone_id || $stop->status !== 'pending')
                || DB::table('iomdms.route_assignments')->where('delivery_staff_id', $actor->getKey())->where('status', 'in_progress')->exists()
                || DB::table('iomdms.route_assignments')->where('vehicle_id', $assignment->vehicle_id)->where('status', 'in_progress')->exists()
                || DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $actor->getKey())->where('status', 'approved')
                    ->whereDate('start_date', '<=', $assignment->schedule_date)->whereDate('end_date', '>=', $assignment->schedule_date)->exists()) {
                $this->invalid('Only today’s approved route with its assigned available vehicle and valid stop order can start.');
            }
            if (DB::table('iomdms.stock_handovers')->where('route_assignment_id', $id)->where('status', 'pending')->exists()) {
                $this->invalid('Verify all pending NET receipts before starting this route.');
            }
            $offers = DB::table('iomdms.stock_handovers')->where('route_assignment_id', $id)->where('type', 'company_to_driver')
                ->where('protocol_version', 1)->where('to_user_id', $actor->getKey())->get();
            $lines = DB::table('iomdms.stock_handover_items')->whereIn('handover_id', $offers->pluck('handover_id'))->get();
            if (! DriverReceiptReadiness::ready($offers, $lines, $actor->getKey()) || (CompanyReceiptFinalization::outstandingRoutes([$id])[$id] ?? true)) {
                $this->invalid('Finalize every required Company receipt before starting. Explicitly not-received NETs remain with Company and do not block a finalized partial receipt.');
            }
            $timestamp = $now->format('Y-m-d H:i:s.uP');
            DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['status' => 'in_progress', 'started_at' => $timestamp]);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'route_assignments', 'entity_id' => $id,
                'action' => 'journey.started', 'timestamp' => $timestamp, 'old_values' => json_encode(['status' => 'scheduled'], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['status' => 'in_progress', 'started_at' => $timestamp, 'business_clock' => app(BusinessClock::class)->context()], JSON_THROW_ON_ERROR)]);
        }, 3);
    }

    /** Finalize the delivery-only responsibility; no return, distance or payment mutation. */
    public function finish(Request $request, string $id): void
    {
        app(BusinessClock::class)->assertWritable();
        DB::transaction(function () use ($request, $id): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = app(ReceiverVerification::class)->actor($request, true);
            abort_unless($actor->supportedRole() === UserRole::Driver, 403);
            $this->lockDriver($actor->getKey());
            $candidate = DB::table('iomdms.route_assignments')->where('assign_id', $id)->where('delivery_staff_id', $actor->getKey())->firstOrFail();
            DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->lockForUpdate()->firstOrFail();
            $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($assignment->delivery_staff_id === $actor->getKey() && $assignment->route_id === $candidate->route_id, 409);
            if ($assignment->status === 'completed') {
                $audit = DB::table('iomdms.audit_logs')->where('entity_type', 'route_assignments')->where('entity_id', $id)->where('action', 'journey.finished')->first();
                $facts = $audit === null ? null : json_decode($audit->new_values, true, flags: JSON_THROW_ON_ERROR);
                if ($audit === null || $audit->actor_user_id !== $actor->getKey() || $assignment->started_at === null || $assignment->finished_at === null
                    || ($facts['status'] ?? null) !== 'completed' || ! is_string($facts['finished_at'] ?? null)
                    || ! CarbonImmutable::parse($facts['finished_at'])->equalTo(CarbonImmutable::parse($assignment->finished_at))) {
                    $this->invalid('The recorded journey completion needs review.');
                }

                return;
            }
            $now = CarbonImmutable::now();
            ['assignment' => $assignment, 'stops' => $stops] = $this->lockedJourney($id, $actor->getKey(), $now);
            if (! app(CompanyStockReturn::class)->read($assignment)['settled']) {
                $this->invalid('Finalize Company receipts and resolve every Driver-held collected NET before finishing. Partial or failed Company receipts do not release Driver custody.');
            }
            if ($stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())
                || $stops->contains(fn ($stop) => $stop->status !== 'completed' || $stop->visit_id === null || $stop->arrived_at === null || $stop->departed_at === null
                    || CarbonImmutable::parse($stop->departed_at)->lessThan(CarbonImmutable::parse($stop->arrived_at)))
                || DB::table('iomdms.route_assignments')->where('vehicle_id', $assignment->vehicle_id)->where('status', 'in_progress')->where('assign_id', '<>', $id)->exists()) {
                $this->invalid('Complete every delivery stop and resolve conflicting journeys before finishing.');
            }
            if (! PreJourneyDispatch::hasInitialOffers($id)) {
                $this->invalid('Finish Journey is available for the new-stock delivery workflow.');
            }
            if (DB::table('iomdms.stock_handovers')->where('route_assignment_id', $id)->whereIn('type', ['company_to_driver', 'driver_to_worker'])->where('status', 'pending')->exists()) {
                $this->invalid('Wait for every pending NET receipt to be finalized.');
            }
            foreach ($stops as $stop) {
                abort_unless(app(WeeklyStockWorkforce::class)->lockAllocationWorker($stop->outside_worker_id) === $stop->zone_id, 409);
                if (! app(PreviousStockCollection::class)->ready($assignment, $stop->outside_worker_id, lock: true)) {
                    $this->invalid('Resolve every previous-stock collection requirement before finishing.');
                }
                if (! app(StopDeliveryReadiness::class)->forWorker($assignment, $stop->outside_worker_id, $actor->getKey())) {
                    $this->invalid('Resolve all pending or Driver-held delivery NETs before finishing.');
                }
            }
            $timestamp = $now->format('Y-m-d H:i:s.uP');
            DB::table('iomdms.route_assignments')->where('assign_id', $id)->update(['status' => 'completed', 'finished_at' => $timestamp]);
            DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'route_assignments', 'entity_id' => $id,
                'action' => 'journey.finished', 'timestamp' => $timestamp, 'old_values' => json_encode(['status' => 'in_progress', 'started_at' => $assignment->started_at, 'finished_at' => null], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['status' => 'completed', 'started_at' => $assignment->started_at, 'finished_at' => $timestamp, 'business_clock' => app(BusinessClock::class)->context()], JSON_THROW_ON_ERROR)]);
        }, 3);
    }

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
            || $assignment->schedule_date !== app(BusinessClock::class)->today()->toDateString()
            || $assignment->started_at === null || CarbonImmutable::parse($assignment->started_at)->greaterThan($now)
            || ! app(BusinessClock::class)->startDateMatches($assignmentId, $assignment->schedule_date, $assignment->started_at)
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
