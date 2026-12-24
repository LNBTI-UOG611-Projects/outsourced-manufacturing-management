<?php

namespace App\Distribution;

use App\Accounts\SupervisorStaffAccess;
use App\BusinessClock;
use App\Manufacturing\DeliveryStockPlanning;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Manufacturing\WorkerItemCustody;
use App\Models\Stock;
use App\Models\User;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class SupervisorRoutePlanning
{
    public const COMPANY = ['latitude' => 7.120398, 'longitude' => 80.103569];

    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WeeklyStockWorkforce $workforce, private readonly DeliveryStockPlanning $weeks, private readonly RouteNameSuggestion $names) {}

    /** @return array<string, mixed> */
    public function index(Request $request): array
    {
        $actor = $this->actor($request);
        $zone = $this->zone($actor);
        $dates = DB::table('iomdms.route_assignments as history')->join('iomdms.routes as historical_route', 'historical_route.route_id', '=', 'history.route_id')
            ->where('historical_route.zone_id', $zone?->zone_id)->distinct()->pluck('history.schedule_date')->all();
        $selection = app(RouteAssignmentFilters::class)->resolve($request, $zone === null ? null : (int) $zone->delivery_day, array_values($dates));
        $filters = $selection['filters'];
        $search = $filters['search'];
        $period = $zone === null ? null : $this->weeks->upcoming((int) $zone->delivery_day, app(BusinessClock::class)->today());
        $query = $this->assignments($zone?->zone_id);
        if ($search !== '') {
            $needle = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('r.route_name', 'ilike', $needle)->orWhere('driver.name', 'ilike', $needle)->orWhere('vehicle.number', 'ilike', $needle)
                ->orWhereExists(fn (Builder $workers) => $workers->from('iomdms.route_stops as searched_stop')->join('iomdms.system_users as searched_worker', 'searched_worker.user_id', '=', 'searched_stop.outside_worker_id')
                    ->whereColumn('searched_stop.route_id', 'r.route_id')->where('searched_worker.name', 'ilike', $needle)));
        }
        if ($filters['status'] !== '') {
            $query->where('r.status', $filters['status']);
        }
        if ($filters['optimization'] !== '') {
            $query->where('r.optimization_status', $filters['optimization']);
        }
        if ($filters['week'] !== 'all') {
            $view = $selection['viewingPeriod'];
            if ($view === null) {
                $query->whereRaw('false');
            } else {
                $query->whereDate('a.schedule_date', '>=', $view['start'])->whereDate('a.schedule_date', '<', $view['end']);
            }
        }

        $assignments = $query->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->paginate(12)->withQueryString()
            ->through(function (stdClass $row): stdClass {
                $row->stop_names = json_decode($row->stop_names, true, flags: JSON_THROW_ON_ERROR);

                return $row;
            });

        $outstanding = CompanyReceiptFinalization::outstandingRoutes(array_values(collect($assignments->items())->map(static fn (stdClass $row): string => $row->assign_id)->all()));
        $progress = JourneyProgress::forAssignments(array_values(collect($assignments->items())->map(static fn (stdClass $row): string => $row->assign_id)->all()));
        $assignments->through(function (stdClass $row) use ($outstanding, $progress): stdClass {
            $row->needs_handover = $outstanding[$row->assign_id] ?? false;
            $row->journey_progress = $progress[$row->assign_id] ?? ['completed' => 0, 'total' => 0, 'current_number' => null, 'current_worker' => null];

            return $row;
        });

        if ($request->header('X-Inertia-Partial-Component') === 'supervisor/route-assignment'
            && $request->header('X-Inertia-Partial-Data') === 'assignments') {
            return ['assignments' => $assignments];
        }

        return ['assignments' => $assignments,
            'zone' => $zone, 'period' => $period, 'company' => self::COMPANY,
            'suggestedName' => $zone === null ? '' : $this->suggestedName($zone, $period['start']),
            'workers' => $zone === null ? [] : $this->workers($actor, $period['start']),
            'drivers' => $zone === null ? [] : $this->drivers($actor, $period['start']),
            'canPlan' => $zone !== null && $this->covered($actor, $zone->zone_id, $period['start']), ...$selection];
    }

    /** @return array{assignment: stdClass, workers: Collection<int, stdClass>, company: array{latitude: float, longitude: float}} */
    public function show(Request $request, string $id, bool $withHistory = true): array
    {
        $actor = $this->actor($request);
        $zone = $this->zone($actor);
        $assignment = $this->assignments($zone?->zone_id)->where('a.assign_id', $id)->addSelect('r.zone_id')->first();
        abort_if($assignment === null, 404);
        $assignment->stop_names = json_decode($assignment->stop_names, true, flags: JSON_THROW_ON_ERROR);
        $stops = DB::table('iomdms.route_stops as stop')->join('iomdms.outside_workers as worker', 'worker.user_id', '=', 'stop.outside_worker_id')
            ->join('iomdms.system_users as account', 'account.user_id', '=', 'worker.user_id')->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.route_stop_visits as visit', fn ($join) => $join->on('visit.route_stop_id', '=', 'stop.stop_id')->where('visit.route_assignment_id', $id))
            ->where('stop.route_id', $assignment->route_id)->orderBy('stop.stop_sequence')->orderBy('stop.stop_id')
            ->get(['worker.user_id', 'account.name', 'staff.employee_code', 'worker.latitude', 'worker.longitude', 'stop.stop_sequence', 'visit.status as visit_status', 'visit.arrived_at', 'visit.departed_at']);
        if (! $withHistory) {
            return ['assignment' => $assignment, 'workers' => $stops, 'company' => self::COMPANY];
        }
        $stockService = app(SupervisorStockCustody::class);
        $stocks = $stockService->stocks($assignment)->get();
        $stockIds = array_values($stocks->map(fn (stdClass $stock): string => $stock->stock_id)->all());
        $items = $stockService->items($stockIds);
        $evidence = app(WorkerItemCustody::class)->evidence($items);
        $history = app(StockReceiptHistory::class)->forStocks($stockIds);
        foreach ($stops as $stop) {
            $ownStocks = $stocks->where('outside_worker_id', $stop->user_id);
            $ownItems = $items->whereIn('stock_id', $ownStocks->pluck('stock_id'));
            $receipts = $ownStocks->flatMap(fn ($stock) => $history[$stock->stock_id] ?? [])->where('assignment_id', $id)->values();
            $pending = $receipts->where('status', 'pending')->flatMap(fn (array $receipt): array => $receipt['offered_numbers'])->unique()->count();
            $itemIds = array_values($ownItems->map(fn (stdClass $item): string => $item->item_id)->all());
            $summary = StockCustodySummary::summarize($itemIds, $evidence, [], (int) $ownStocks->sum('planned_quantity'));
            $summary['counts']['pending'] = $pending;
            $stop->delivery = ['custody_status' => $summary['status'], 'counts' => $summary['counts'], 'receipts' => $receipts->all()];
        }

        return ['assignment' => $assignment, 'workers' => $stops, 'company' => self::COMPANY];
    }

    public function create(Request $request): string
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $data = RoutePlanInput::validate($request);

        return DB::transaction(function () use ($request, $data): string {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = $this->actor($request);
            $zoneId = $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zoneId !== null && $this->access->currentAssignments($actor)->where('zone_id', $zoneId)->exists(), 403);
            $actor = $this->access->actor($request, lock: true);
            $zone = DB::table('iomdms.zones')->where('zone_id', $zoneId)->firstOrFail();
            $period = $this->weeks->upcoming((int) $zone->delivery_day, app(BusinessClock::class)->today());
            RoutePlanInput::deliveryDate($data['schedule_date'], $period);
            if (! $this->covered($actor, $zoneId, $period['start'])) {
                throw ValidationException::withMessages(['schedule_date' => 'Your zone assignment must cover the complete delivery week without conflicts.']);
            }
            DB::table('iomdms.delivery_staff')->where('user_id', $data['driver_id'])->lockForUpdate()->first();
            User::query()->whereKey($data['driver_id'])->sharedLock()->first();
            DB::table('iomdms.company_staff')->where('user_id', $data['driver_id'])->sharedLock()->first();
            DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $data['driver_id'])->orderBy('leave_request_id')->sharedLock()->get();
            $vehicle = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $data['driver_id'])->lockForUpdate()->first();
            $driver = collect($this->drivers($actor, $period['start']))->firstWhere('user_id', $data['driver_id']);
            if ($driver === null || $vehicle === null || $vehicle->vehicle_id !== $driver['vehicle_id']) {
                throw ValidationException::withMessages(['driver_id' => 'Select a verified zone Driver with an available registered vehicle and no leave or scheduling conflict.']);
            }
            $orderedLocks = $data['worker_ids'];
            sort($orderedLocks, SORT_STRING);
            foreach ($orderedLocks as $id) {
                abort_unless($this->workforce->lockAllocationWorker($id) === $zoneId, 404);
                User::query()->whereKey($id)->sharedLock()->first();
                DB::table('iomdms.company_staff')->where('user_id', $id)->sharedLock()->first();
            }
            DB::table('iomdms.stocks')->whereIn('outside_worker_id', $orderedLocks)->whereDate('week_start_date', $period['start'])->orderBy('stock_id')->sharedLock()->get();
            $eligible = array_column($this->workers($actor, $period['start']), 'user_id');
            if (array_diff($data['worker_ids'], $eligible) !== []) {
                throw ValidationException::withMessages(['worker_ids' => 'Select verified zone Workers with valid GPS and assigned NETs for this week, not already scheduled on another route.']);
            }
            $routeId = (string) Str::uuid();
            $assignmentId = (string) Str::uuid();
            $name = $this->names->resolve($data['route_name'], $data['name_automatic'], $zone->zone_name, $period['start'], $this->zoneNames($zoneId), $this->scheduledRouteCount($zoneId, $period['start']));
            $byId = array_column($this->workers($actor, $period['start']), null, 'user_id');
            $points = [self::COMPANY];
            foreach ($data['worker_ids'] as $workerId) {
                $points[] = ['latitude' => (float) $byId[$workerId]['latitude'], 'longitude' => (float) $byId[$workerId]['longitude']];
            }
            $evidence = app(RouteOptimizationEvidence::class)->savedState($data['worker_ids'], $points);
            $route = ['route_id' => $routeId, 'zone_id' => $zoneId, 'route_name' => $name, 'status' => 'proposed',
                'optimization_status' => $evidence['optimization_status'], 'estimated_duration_min' => $evidence['estimated_duration_min']];
            DB::table('iomdms.routes')->insert($route);
            $stops = [];
            foreach ($data['worker_ids'] as $index => $worker) {
                $stops[] = ['route_id' => $routeId, 'outside_worker_id' => $worker, 'stop_sequence' => $index + 1];
            }
            DB::table('iomdms.route_stops')->insert($stops);
            $assignment = ['assign_id' => $assignmentId, 'route_id' => $routeId, 'delivery_staff_id' => $data['driver_id'],
                'vehicle_id' => $vehicle->vehicle_id, 'schedule_date' => $period['start'], 'status' => 'scheduled', 'planned_dist_km' => $evidence['planned_dist_km']];
            DB::table('iomdms.route_assignments')->insert($assignment);
            foreach ([['routes', $routeId, 'route.created', $route], ['route_stops', $routeId, 'route.stops_updated', ['worker_ids' => $data['worker_ids']]], ['route_assignments', $assignmentId, 'journey.created', $assignment]] as [$entity, $id, $action, $values]) {
                DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => $entity, 'entity_id' => $id, 'action' => $action, 'new_values' => json_encode($values, JSON_THROW_ON_ERROR)]);
            }

            return $assignmentId;
        }, 3);
    }

    public function transition(Request $request, string $id, string $action): void
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $data = $request->validate(['reason' => [$action === 'cancel' ? 'required' : 'nullable', 'string', 'max:1000']]);
        $reason = trim($data['reason'] ?? '');
        if ($action === 'cancel' && $reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a cancellation reason.']);
        }
        DB::transaction(function () use ($request, $id, $action, $reason): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = $this->actor($request);
            $zone = $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zone !== null && $this->access->currentAssignments($actor)->where('zone_id', $zone)->exists(), 403);
            $actor = $this->access->actor($request, lock: true);
            $candidate = $this->assignments($zone)->where('a.assign_id', $id)->first();
            abort_if($candidate === null, 404);
            $drivers = DB::table('iomdms.route_assignments')->where('route_id', $candidate->route_id)
                ->orderBy('delivery_staff_id')->distinct()->pluck('delivery_staff_id');
            foreach ($drivers as $driver) {
                DB::table('iomdms.delivery_staff')->where('user_id', $driver)->lock('FOR NO KEY UPDATE')->firstOrFail();
            }
            $route = DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->where('zone_id', $zone)->lockForUpdate()->firstOrFail();
            $assignments = DB::table('iomdms.route_assignments')->where('route_id', $route->route_id)->orderBy('assign_id')->lockForUpdate()->get();
            RouteLifecycleRules::authorizeTransition($route->status, $action, $assignments->all(),
                $this->protectedAssignments()->where('p.route_id', $route->route_id)->exists());
            if ($action === 'approve') {
                foreach ($assignments->where('status', 'scheduled') as $assignment) {
                    if ($assignment->schedule_date < app(BusinessClock::class)->today()->toDateString()
                        || ! $this->covered($actor, $zone, $assignment->schedule_date)) {
                        throw ValidationException::withMessages(['lifecycle' => 'The delivery date or your zone coverage is no longer eligible.']);
                    }
                    $driver = collect($this->drivers($actor, $assignment->schedule_date, $assignment->assign_id))->firstWhere('user_id', $assignment->delivery_staff_id);
                    if ($driver === null || $driver['vehicle_id'] !== $assignment->vehicle_id) {
                        throw ValidationException::withMessages(['lifecycle' => 'The assigned Driver or vehicle is no longer eligible.']);
                    }
                    $stops = DB::table('iomdms.route_stops')->where('route_id', $route->route_id)->orderBy('stop_sequence')->lockForUpdate()->get();
                    $eligible = array_column($this->workers($actor, $assignment->schedule_date, $assignment->assign_id), 'user_id');
                    if ($stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())
                        || array_diff($stops->pluck('outside_worker_id')->all(), $eligible) !== []) {
                        throw ValidationException::withMessages(['lifecycle' => 'Review the saved stops: Workers, GPS, assigned NETs or scheduling eligibility have changed.']);
                    }
                }
            }
            $status = $action === 'approve' ? 'approved' : 'cancelled';
            DB::table('iomdms.routes')->where('route_id', $route->route_id)->update(['status' => $status]);
            if ($action === 'cancel') {
                foreach ($assignments->where('status', 'scheduled') as $assignment) {
                    DB::table('iomdms.route_assignments')->where('assign_id', $assignment->assign_id)->update(['status' => 'cancelled']);
                    $this->lifecycleAudit($actor, 'route_assignments', $assignment->assign_id, 'journey.cancelled', ['status' => 'scheduled'], ['status' => 'cancelled', 'reason' => $reason]);
                }
            }
            $this->lifecycleAudit($actor, 'routes', $route->route_id, 'route.'.$status, ['status' => $route->status], ['status' => $status, 'reason' => $reason]);
        }, 3);
    }

    /** @param array<string, mixed> $before
     * @param  array<string, mixed>  $after
     */
    private function lifecycleAudit(User $actor, string $entity, string $id, string $action, array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => $entity, 'entity_id' => $id, 'action' => $action,
            'old_values' => json_encode($before, JSON_THROW_ON_ERROR), 'new_values' => json_encode($after, JSON_THROW_ON_ERROR)]);
    }

    private function protectedAssignments(): Builder
    {
        return DB::table('iomdms.route_assignments as p')->where(function (Builder $query): void {
            $query->whereNotIn('p.status', ['scheduled', 'cancelled']);
            foreach (RouteLifecycleRules::PROTECTED_FIELDS as $field) {
                $query->orWhereNotNull('p.'.$field);
            }
            foreach (RouteLifecycleRules::DEPENDENT_TABLES as $table) {
                $query->orWhereExists(fn (Builder $dependency) => $dependency->from('iomdms.'.$table.' as dependency')->whereColumn('dependency.route_assignment_id', 'p.assign_id'));
            }
        });
    }

    /** @return array{route_name: string, schedule_date: string} */
    public function nameSuggestion(Request $request): array
    {
        $actor = $this->actor($request);
        $data = $request->validate(['schedule_date' => ['required', 'date_format:Y-m-d']]);
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        $period = $this->weeks->upcoming((int) $zone->delivery_day, app(BusinessClock::class)->today());
        RoutePlanInput::deliveryDate($data['schedule_date'], $period);

        return ['route_name' => $this->suggestedName($zone, $period['start']), 'schedule_date' => $period['start']];
    }

    private function suggestedName(stdClass $zone, string $date): string
    {
        return $this->names->next($zone->zone_name, $date, $this->zoneNames($zone->zone_id), $this->scheduledRouteCount($zone->zone_id, $date));
    }

    /** @return list<string> */
    private function zoneNames(string $zone): array
    {
        return array_values(DB::table('iomdms.routes')->where('zone_id', $zone)->pluck('route_name')->all());
    }

    private function scheduledRouteCount(string $zone, string $date): int
    {
        return DB::table('iomdms.route_assignments as assignment')->join('iomdms.routes as route', 'route.route_id', '=', 'assignment.route_id')
            ->where('route.zone_id', $zone)->whereDate('assignment.schedule_date', $date)->distinct()->count('route.route_id');
    }

    /** @return list<array{latitude: float, longitude: float}> */
    public function roadWaypoints(Request $request): array
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'worker_ids' => ['required', 'array', 'list', 'min:1', 'max:49'],
            'worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'assignment_id' => ['nullable', 'uuid'],
        ]);
        $unexpected = array_diff(array_keys($request->except('_token')), ['worker_ids', 'assignment_id']);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, 'This field is not accepted.'));
        }
        $ids = array_map(strtolower(...), $data['worker_ids']);
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        if (isset($data['assignment_id'])) {
            $saved = $this->show($request, $data['assignment_id'], withHistory: false);
            $workers = $saved['workers']->map(fn (stdClass $worker): array => get_object_vars($worker))->values()->all();
            if (array_column($workers, 'user_id') !== $ids || DB::table('iomdms.outside_workers')->whereIn('user_id', $ids)->where('zone_id', $zone->zone_id)->count() !== count($ids)) {
                throw ValidationException::withMessages(['worker_ids' => 'Use the saved stop sequence for this zone route.']);
            }
        } else {
            $workers = $this->workers($actor, $this->weeks->upcoming((int) $zone->delivery_day, app(BusinessClock::class)->today())['start']);
        }
        $byId = array_column($workers, null, 'user_id');
        $points = [self::COMPANY];
        foreach ($ids as $id) {
            $worker = $byId[$id] ?? null;
            if ($worker === null || ! is_numeric($worker['latitude']) || ! is_numeric($worker['longitude'])
                || abs((float) $worker['latitude']) > 90 || abs((float) $worker['longitude']) > 180) {
                throw ValidationException::withMessages(['worker_ids' => 'A stop is no longer eligible or has missing GPS coordinates. Refresh the route.']);
            }
            $points[] = ['latitude' => (float) $worker['latitude'], 'longitude' => (float) $worker['longitude']];
        }

        return $points;
    }

    private function requireSupervisor(Request $request): void
    {
        abort_unless($request->user() instanceof User && $request->user()->supportedRole() === UserRole::Supervisor, 403);
    }

    private function actor(Request $request): User
    {
        $this->requireSupervisor($request);

        return $this->access->actor($request);
    }

    private function zone(User $actor): ?stdClass
    {
        $id = $this->workforce->currentZone($actor->getKey(), app(BusinessClock::class)->today())['zoneId'];

        return $id !== null && $this->access->currentAssignments($actor)->where('zone_id', $id)->exists()
            ? DB::table('iomdms.zones')->where('zone_id', $id)->first(['zone_id', 'zone_name', 'delivery_day']) : null;
    }

    private function covered(User $actor, string $zone, string $date): bool
    {
        $week = CarbonImmutable::parse($date, Stock::BUSINESS_TIMEZONE);

        return $this->workforce->coversWeek($actor->getKey(), $zone, app(BusinessClock::class)->today(), $week)
            && ! $this->workforce->hasWeekConflict($actor->getKey(), $zone, $week);
    }

    private function assignments(?string $zone): Builder
    {
        return DB::table('iomdms.route_assignments as a')->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'a.delivery_staff_id')->join('iomdms.vehicles as vehicle', 'vehicle.vehicle_id', '=', 'a.vehicle_id')
            ->when($zone === null, fn (Builder $q) => $q->whereRaw('false'), fn (Builder $q) => $q->where('r.zone_id', $zone))
            ->select('a.assign_id', 'a.route_id', 'a.schedule_date', 'a.status', 'r.route_name', 'r.status as route_status', 'r.optimization_status', 'driver.name as driver_name', 'vehicle.number as vehicle_number', 'a.planned_dist_km', 'r.estimated_duration_min')
            ->selectSub($this->protectedAssignments()->whereColumn('p.route_id', 'r.route_id')->selectRaw('count(*)'), 'protected_count')
            ->selectRaw("(SELECT coalesce(jsonb_agg(account.name ORDER BY stop.stop_sequence, stop.stop_id), '[]'::jsonb) FROM iomdms.route_stops stop JOIN iomdms.system_users account ON account.user_id = stop.outside_worker_id WHERE stop.route_id = r.route_id)::text AS stop_names")
            ->selectRaw('(SELECT count(*) FROM iomdms.route_stops stop WHERE stop.route_id = r.route_id) AS stop_count');
    }

    /** @return list<array<string, mixed>> */
    private function workers(User $actor, string $date, ?string $exclude = null): array
    {
        return array_values($this->access->verifiedAccounts($this->access->query($actor)->where('system_users.role', UserRole::Worker->value)
            ->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'system_users.user_id')
            ->whereDate('stock.week_start_date', $date)->where('stock.status', 'nets_assigned')->whereNotNull('stock.net_type_id')
            ->whereRaw('(SELECT count(*) FROM iomdms.stock_items item WHERE item.stock_id = stock.stock_id) = stock.planned_quantity')
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.stock_items as item')->whereColumn('item.stock_id', 'stock.stock_id')->whereColumn('item.net_type_id', '<>', 'stock.net_type_id'))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.route_stops as stop')->join('iomdms.route_assignments as a', 'a.route_id', '=', 'stop.route_id')
                ->whereColumn('stop.outside_worker_id', 'system_users.user_id')->whereDate('a.schedule_date', $date)->where('a.status', '<>', 'cancelled')
                ->when($exclude !== null, fn (Builder $q) => $q->where('a.assign_id', '<>', $exclude)))
            ->addSelect('stock.planned_quantity')->orderBy('system_users.name')->orderBy('system_users.user_id'))
            ->map(fn (User $worker): array => ['user_id' => $worker->getKey(), 'name' => $worker->name,
                'employee_code' => $worker->getAttribute('employee_code'), 'latitude' => $worker->getAttribute('latitude'),
                'longitude' => $worker->getAttribute('longitude'), 'net_count' => (int) $worker->getAttribute('planned_quantity')])->all());
    }

    /** @return list<array<string, mixed>> */
    private function drivers(User $actor, string $date, ?string $exclude = null): array
    {
        return array_values($this->access->verifiedAccounts($this->access->query($actor)->where('system_users.role', UserRole::Driver->value)->where('vehicle.status', 'available')
            ->whereRaw("btrim(driver_profile.licence_no) <> ''")
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.driver_leave_requests as leave')->whereColumn('leave.delivery_staff_id', 'system_users.user_id')
                ->where('leave.status', 'approved')->whereDate('leave.start_date', '<=', $date)->whereDate('leave.end_date', '>=', $date))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.route_assignments as a')->where('a.status', '<>', 'cancelled')
                ->when($exclude !== null, fn (Builder $q) => $q->where('a.assign_id', '<>', $exclude))
                ->where(fn (Builder $resource) => $resource->whereColumn('a.delivery_staff_id', 'system_users.user_id')->orWhereColumn('a.vehicle_id', 'vehicle.vehicle_id'))
                ->where(fn (Builder $time) => $time->whereDate('a.schedule_date', $date)->orWhere('a.status', 'in_progress')))
            ->addSelect('vehicle.vehicle_id')->orderBy('system_users.name')->orderBy('system_users.user_id'))
            ->map(fn (User $driver): array => ['user_id' => $driver->getKey(), 'name' => $driver->name,
                'vehicle_id' => $driver->getAttribute('vehicle_id'), 'vehicle_number' => $driver->getAttribute('vehicle_number')])->all());
    }
}
