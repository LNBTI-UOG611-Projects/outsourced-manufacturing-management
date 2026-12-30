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
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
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
        $selection = app(RouteAssignmentFilters::class)->resolve($request, $zone !== null, array_values($dates));
        $filters = $selection['filters'];
        $search = $filters['search'];
        $period = $zone === null ? null : $this->weeks->upcoming(app(BusinessClock::class)->today());
        $query = $this->assignments($zone?->zone_id);
        if ($search !== '') {
            $needle = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('r.route_name', 'ilike', $needle)->orWhere('driver.name', 'ilike', $needle)->orWhere('vehicle.number', 'ilike', $needle)
                ->orWhereExists(fn (Builder $workers) => $workers->from('iomdms.route_stops as searched_stop')->join('iomdms.system_users as searched_worker', 'searched_worker.user_id', '=', 'searched_stop.outside_worker_id')
                    ->whereColumn('searched_stop.route_id', 'r.route_id')->where('searched_worker.name', 'ilike', $needle)));
        }
        if ($filters['week'] !== 'all') {
            $view = $selection['viewingPeriod'];
            if ($view === null) {
                $query->whereRaw('false');
            } else {
                $query->whereDate('a.schedule_date', '>=', $view['start'])->whereDate('a.schedule_date', '<', $view['end']);
            }
        }
        $statusCountQuery = (clone $query)->select('r.status');
        if ($filters['optimization'] !== '') {
            $statusCountQuery->where('r.optimization_status', $filters['optimization']);
        }
        $optimizationCountQuery = (clone $query)->select('r.optimization_status');
        if ($filters['status'] !== '') {
            $optimizationCountQuery->where('r.status', $filters['status']);
        }
        if ($filters['status'] !== '') {
            $query->where('r.status', $filters['status']);
        }
        if ($filters['optimization'] !== '') {
            $query->where('r.optimization_status', $filters['optimization']);
        }

        $assignments = $query->addSelect('driver.user_id as driver_photo_id', 'driver.profile_pic as driver_photo')
            ->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->paginate(12)->withQueryString()
            ->through(function (stdClass $row): stdClass {
                $row->stop_names = json_decode($row->stop_names, true, flags: JSON_THROW_ON_ERROR);
                $row->driver_photo_url = is_string($row->driver_photo) && $row->driver_photo !== ''
                    ? route('supervisor.zone-staff.photo', $row->driver_photo_id, absolute: false).'?v='.hash('sha256', $row->driver_photo)
                    : null;
                unset($row->driver_photo_id, $row->driver_photo);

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

        $statusCounts = DB::query()->fromSub($statusCountQuery, 'filtered_routes')->selectRaw("count(*) as all_routes, count(*) filter (where status = 'proposed') as proposed, count(*) filter (where status = 'approved') as approved, count(*) filter (where status = 'cancelled') as cancelled")->first();
        $optimizationCounts = DB::query()->fromSub($optimizationCountQuery, 'filtered_routes')->selectRaw("count(*) as all_routes, count(*) filter (where optimization_status = 'optimized') as optimized, count(*) filter (where optimization_status = 'not_optimized') as not_optimized")->first();

        $planningRoutes = $zone === null || ($request->expectsJson() && $request->header('X-IOMDMS-Planning') === 'guided')
            ? [] : $this->planningRoutes($zone->zone_id, $period['start']);

        return ['assignments' => $assignments,
            'statusCounts' => ['all' => (int) $statusCounts->all_routes, 'proposed' => (int) $statusCounts->proposed, 'approved' => (int) $statusCounts->approved, 'cancelled' => (int) $statusCounts->cancelled],
            'optimizationCounts' => ['all' => (int) $optimizationCounts->all_routes, 'optimized' => (int) $optimizationCounts->optimized, 'not_optimized' => (int) $optimizationCounts->not_optimized],
            'zone' => $zone, 'period' => $period, 'company' => self::COMPANY,
            'suggestedName' => $zone === null ? '' : $this->suggestedName($zone, $period['start']),
            'routeStops' => $zone === null || ($request->expectsJson() && $request->header('X-IOMDMS-Planning') === 'guided')
                ? [] : app(UpcomingRouteStops::class)->forZone($zone->zone_id, $period['start']),
            'planningRoutes' => $planningRoutes,
            'workers' => $zone === null ? [] : $this->workers($actor, $period['start']),
            'drivers' => $zone === null ? [] : $this->drivers($actor, $period['start'], null,
                array_column(array_values(array_filter($planningRoutes, fn (array $route): bool => $route['editable'])), 'assignment_id')),
            'canPlan' => $zone !== null && $this->covered($actor, $zone->zone_id, $period['start']), ...$selection];
    }

    /** @return list<array<string, mixed>> */
    private function planningRoutes(string $zoneId, string $date): array
    {
        $assignments = DB::table('iomdms.route_assignments as assignment')
            ->join('iomdms.routes as route', 'route.route_id', '=', 'assignment.route_id')
            ->join('iomdms.system_users as driver', 'driver.user_id', '=', 'assignment.delivery_staff_id')
            ->join('iomdms.vehicles as vehicle', 'vehicle.vehicle_id', '=', 'assignment.vehicle_id')
            ->where('route.zone_id', $zoneId)->whereDate('assignment.schedule_date', $date)
            ->where('route.status', '<>', 'cancelled')->where('assignment.status', '<>', 'cancelled')
            ->orderBy('route.route_name')->orderBy('assignment.assign_id')
            ->select(['assignment.assign_id', 'assignment.route_id', 'assignment.delivery_staff_id', 'assignment.vehicle_id',
                'assignment.status as journey_status', 'route.route_name', 'route.status as route_status',
                'driver.name as driver_name', 'vehicle.number as vehicle_number'])
            ->selectRaw('route.xmin::text as route_version, assignment.xmin::text as assignment_version')->get();
        if ($assignments->isEmpty()) {
            return [];
        }
        $stops = DB::table('iomdms.route_stops')->whereIn('route_id', $assignments->pluck('route_id'))
            ->orderBy('stop_sequence')->orderBy('stop_id')->get(['route_id', 'outside_worker_id'])->groupBy('route_id');
        $assignmentCounts = $assignments->countBy('route_id');

        return array_values($assignments->map(function (stdClass $assignment) use ($stops, $assignmentCounts): array {
            $editable = $assignment->route_status === 'proposed' && $assignmentCounts->get($assignment->route_id) === 1;
            if ($editable) {
                try {
                    $editable = $this->assertStructuralEdit($assignment->route_id, lock: false)->count() === 1;
                } catch (ValidationException) {
                    $editable = false;
                }
            }

            return ['assignment_id' => $assignment->assign_id, 'route_id' => $assignment->route_id,
                'route_name' => $assignment->route_name, 'route_status' => $assignment->route_status,
                'journey_status' => $assignment->journey_status, 'editable' => $editable,
                'driver_id' => $assignment->delivery_staff_id, 'driver_name' => $assignment->driver_name,
                'vehicle_id' => $assignment->vehicle_id, 'vehicle_number' => $assignment->vehicle_number,
                'expected' => ['route' => $assignment->route_version, 'assignment' => $assignment->assignment_version],
                'worker_ids' => $stops->get($assignment->route_id, collect())->pluck('outside_worker_id')->all()];
        })->all());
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
        return $this->persist($request);
    }

    /** @return array<string, mixed> */
    public function suggestWeeklyRoutes(Request $request, OpenRouteServiceOptimization $optimization): array
    {
        $actor = $this->actor($request);
        $data = RoutePlanInput::weeklyConfiguration($request);
        if (($data['planning_mode'] ?? null) === 'stops') {
            return $this->suggestUpcomingStops($actor, $data, $optimization);
        }
        $editing = $data['editing_assignment_id'] ?? null;
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        $period = $this->weeks->upcoming();
        if ($editing !== null) {
            $context = $this->editContext($request, $editing);
            $period = $context['period'];
            if (count($data['routes']) !== 1) {
                throw ValidationException::withMessages(['routes' => 'Editing one Proposed route cannot create additional assignments.']);
            }
        }
        if ($period['start'] !== $data['expected_week_start_date'] || ! $this->covered($actor, $zone->zone_id, $period['start'])) {
            throw ValidationException::withMessages(['week' => 'The delivery week or your zone coverage changed. Reload this plan.']);
        }
        $workers = $this->workers($actor, $period['start'], $editing);
        $ids = array_values(array_map(strtolower(...), $data['worker_ids']));
        $available = array_column($workers, 'user_id');
        $expected = $available;
        sort($expected);
        $submitted = $ids;
        sort($submitted);
        if (($editing === null && $expected !== $submitted) || array_diff($ids, $available) !== [] || count($data['routes']) > count($ids)) {
            throw ValidationException::withMessages(['workers' => 'Review eligible Worker stocks. Every Worker must be allocated once and each route needs at least one stop.']);
        }
        $drivers = array_column($this->drivers($actor, $period['start'], $editing), null, 'user_id');
        foreach ($data['routes'] as $route) {
            $driver = $drivers[strtolower($route['driver_id'])] ?? null;
            if ($driver === null || $driver['vehicle_id'] !== strtolower($route['vehicle_id'])) {
                throw ValidationException::withMessages(['driver' => 'Select different eligible Drivers and their available registered vehicles.']);
            }
        }
        $byId = array_column($workers, null, 'user_id');
        $points = [self::COMPANY];
        $quantities = [0];
        $stocks = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $ids)->whereDate('week_start_date', $period['start'])->where('status', '<>', 'cancelled')
            ->select('stock_id', 'outside_worker_id', 'planned_quantity', 'net_type_id')->selectRaw('xmin::text AS version')->get()->keyBy('outside_worker_id');
        $versions = [];
        foreach ($ids as $id) {
            $worker = $byId[$id];
            if (! is_numeric($worker['latitude']) || ! is_numeric($worker['longitude'])) {
                throw ValidationException::withMessages(['workers' => 'A Worker needs valid manufacturing-location coordinates.']);
            }
            $stock = $stocks->get($id);
            if ($stock === null || (int) $stock->planned_quantity !== $worker['net_count']) {
                throw ValidationException::withMessages(['stocks' => 'A Worker stock changed. Refresh before optimizing.']);
            }
            $this->weeks->capacity($id, $stock->net_type_id, $period['start'], (int) $stock->planned_quantity, $stock->stock_id);
            $points[] = ['latitude' => (float) $worker['latitude'], 'longitude' => (float) $worker['longitude']];
            $quantities[] = (int) $stock->planned_quantity;
            $versions[] = ['outside_worker_id' => $id, 'stock_id' => $stock->stock_id, 'version' => $stock->version];
        }

        return [...$optimization->suggestRoutes($ids, $points, array_column($data['routes'], 'key'), $quantities), 'stock_expected' => $versions];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function suggestUpcomingStops(User $actor, array $data, OpenRouteServiceOptimization $optimization): array
    {
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        $period = $this->weeks->upcoming(app(BusinessClock::class)->today());
        if ($period['start'] !== $data['expected_week_start_date'] || ! $this->covered($actor, $zone->zone_id, $period['start'])) {
            throw ValidationException::withMessages(['week' => 'The delivery week or your zone coverage changed. Reload this plan.']);
        }
        $routes = $this->planningRoutes($zone->zone_id, $period['start']);
        $editable = array_values(array_filter($routes, fn (array $route): bool => $route['editable']));
        $editingIds = array_column($editable, 'assignment_id');
        $submittedEditing = array_map(strtolower(...), $data['editing_assignment_ids'] ?? []);
        sort($editingIds);
        sort($submittedEditing);
        if ($editingIds !== $submittedEditing || isset($data['editing_assignment_id'])) {
            throw ValidationException::withMessages(['routes' => 'The editable Proposed routes changed. Reload before optimizing.']);
        }
        $lockedIds = array_unique(array_merge(...array_map(fn (array $route): array => $route['worker_ids'],
            array_values(array_filter($routes, fn (array $route): bool => ! $route['editable'])))));
        $stops = array_column(app(UpcomingRouteStops::class)->forZone($zone->zone_id, $period['start']), null, 'user_id');
        $required = array_values(array_diff(array_keys($stops), $lockedIds));
        $ids = array_values(array_map(strtolower(...), $data['worker_ids']));
        $expected = $required;
        sort($expected);
        $submitted = $ids;
        sort($submitted);
        if ($expected === [] || $expected !== $submitted || count($data['routes']) > count($ids)) {
            throw ValidationException::withMessages(['workers' => 'Each uncovered delivery or collection stop must be assigned exactly once. Reload this plan.']);
        }
        $configured = array_column($data['routes'], 'key');
        foreach ($editingIds as $editingId) {
            if (! in_array($editingId, $configured, true)) {
                throw ValidationException::withMessages(['routes' => 'Every editable Proposed route must be included in this plan.']);
            }
        }
        if (isset($data['selected_route_keys'])) {
            $selection = RoutePlanInput::selectedStopPool($data['routes'], $data['selected_route_keys'], $required);
            $ids = $selection['worker_ids'];
            $configured = $selection['route_keys'];
        }
        $drivers = array_column($this->drivers($actor, $period['start'], null, $editingIds), null, 'user_id');
        foreach ($data['routes'] as $route) {
            $driver = $drivers[strtolower($route['driver_id'])] ?? null;
            if ($driver === null || $driver['vehicle_id'] !== strtolower($route['vehicle_id'])) {
                throw ValidationException::withMessages(['driver' => 'Select different eligible Drivers and their available registered vehicles.']);
            }
        }
        $points = [self::COMPANY];
        $quantities = [0];
        foreach ($ids as $id) {
            $stop = $stops[$id];
            if (! is_numeric($stop['latitude']) || ! is_numeric($stop['longitude'])
                || abs((float) $stop['latitude']) > 90 || abs((float) $stop['longitude']) > 180) {
                throw ValidationException::withMessages(['workers' => 'A Worker needs valid manufacturing-location coordinates.']);
            }
            $points[] = ['latitude' => (float) $stop['latitude'], 'longitude' => (float) $stop['longitude']];
            $quantities[] = $stop['net_count'];
        }

        return $optimization->suggestRoutes($ids, $points, $configured, $quantities);
    }

    /** @return list<string> */
    public function saveUpcomingRoutes(Request $request): array
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $data = RoutePlanInput::upcomingRoutes($request);

        return DB::transaction(function () use ($request, $data): array {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = $this->access->actor($request, lock: true);
            $zoneId = $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zoneId !== null && $this->access->currentAssignments($actor)->where('zone_id', $zoneId)->exists(), 403);
            $zone = DB::table('iomdms.zones')->where('zone_id', $zoneId)->firstOrFail();
            $period = $this->weeks->upcoming(app(BusinessClock::class)->today());
            if ($period['start'] !== $data['expected_week_start_date'] || ! $this->covered($actor, $zoneId, $period['start'])) {
                throw ValidationException::withMessages(['week' => 'The upcoming delivery week or your zone coverage changed. Reload this plan.']);
            }
            $currentRoutes = $this->planningRoutes($zoneId, $period['start']);
            $editable = array_column(array_values(array_filter($currentRoutes, fn (array $route): bool => $route['editable'])), null, 'assignment_id');
            $submitted = array_map(strtolower(...), array_column($data['routes'], 'key'));
            $editableIds = array_keys($editable);
            if (array_diff($editableIds, $submitted) !== [] || DB::table('iomdms.route_assignments')->whereIn('assign_id', array_diff($submitted, $editableIds))->exists()) {
                throw ValidationException::withMessages(['routes' => 'Review every editable Proposed route and reload if the plan changed.']);
            }
            $lockedIds = array_unique(array_merge(...array_map(fn (array $route): array => $route['worker_ids'],
                array_values(array_filter($currentRoutes, fn (array $route): bool => ! $route['editable'])))));
            $available = array_column(app(UpcomingRouteStops::class)->forZone($zoneId, $period['start']), null, 'user_id');
            $required = array_values(array_diff(array_keys($available), $lockedIds));
            $allocated = [];
            foreach ($data['routes'] as $route) {
                foreach ($route['worker_ids'] as $workerId) {
                    $allocated[] = strtolower($workerId);
                }
            }
            $unique = array_unique($allocated);
            $sortedRequired = $required;
            sort($sortedRequired);
            sort($allocated);
            if ($required === [] || count($unique) !== count($allocated) || $sortedRequired !== $allocated || count($data['routes']) > count($required)) {
                throw ValidationException::withMessages(['workers' => 'Every eligible uncovered Worker must appear in exactly one Proposed route.']);
            }
            foreach ($unique as $workerId) {
                abort_unless($this->workforce->lockAllocationWorker($workerId) === $zoneId, 404);
                $stop = $available[$workerId];
                if (! is_numeric($stop['latitude']) || ! is_numeric($stop['longitude'])
                    || abs((float) $stop['latitude']) > 90 || abs((float) $stop['longitude']) > 180) {
                    throw ValidationException::withMessages(['workers' => 'A selected Worker needs valid manufacturing-location coordinates.']);
                }
            }
            $stocks = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $unique)
                ->whereDate('week_start_date', $period['start'])->where('status', '<>', 'cancelled')
                ->orderBy('stock_id')->lockForUpdate()->get();
            if (DB::table('iomdms.stock_handovers')->whereIn('stock_id', $stocks->pluck('stock_id'))->exists()) {
                throw ValidationException::withMessages(['stocks' => 'Stock custody has started. Reload and review the route plan.']);
            }
            if (DB::table('iomdms.stock_items')->whereIn('stock_id', $stocks->pluck('stock_id'))
                ->where(fn (Builder $items) => $items->where('status', '<>', 'planned')->orWhere('progress_percent', '<>', 0))->exists()
                || DB::table('iomdms.stock_item_discrepancies as discrepancy')
                    ->join('iomdms.stock_items as item', 'item.item_id', '=', 'discrepancy.stock_item_id')
                    ->whereIn('item.stock_id', $stocks->pluck('stock_id'))->exists()) {
                throw ValidationException::withMessages(['stocks' => 'Manufacturing or discrepancy history prevents changing this route plan.']);
            }
            foreach ($stocks as $stock) {
                if (! in_array($stock->status, ['planned', 'nets_assigned'], true)) {
                    throw ValidationException::withMessages(['stocks' => 'A Worker stock is no longer available for route planning. Reload this plan.']);
                }
                $qualified = DB::table('iomdms.worker_qualifications as skill')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'skill.net_type_id')
                    ->where('skill.outside_worker_id', $stock->outside_worker_id)->where('skill.net_type_id', $stock->net_type_id)
                    ->where('skill.status', 'qualified')->where('net.status', 'active')->first(['skill.weekly_capacity']);
                if ($qualified === null || (int) $qualified->weekly_capacity < (int) $stock->planned_quantity) {
                    throw ValidationException::withMessages(['stocks' => 'A Worker qualification or weekly capacity changed. Reload this plan.']);
                }
                $this->weeks->capacity($stock->outside_worker_id, $stock->net_type_id, $period['start'], (int) $stock->planned_quantity, $stock->stock_id);
            }
            $drivers = array_column($this->drivers($actor, $period['start'], null, $editableIds), null, 'user_id');
            $knownNames = array_values(DB::table('iomdms.routes')->where('zone_id', $zoneId)
                ->whereNotIn('route_id', array_column($editable, 'route_id'))->get(['route_name'])
                ->map(fn (stdClass $route): string => $route->route_name)->all());
            $routeCount = $this->scheduledRouteCount($zoneId, $period['start']);
            $prepared = [];
            foreach ($data['routes'] as $position => $entry) {
                $key = strtolower($entry['key']);
                $existing = $editable[$key] ?? null;
                if ($existing !== null) {
                    $savedRoute = DB::table('iomdms.routes')->where('route_id', $existing['route_id'])
                        ->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->firstOrFail();
                    $savedAssignment = DB::table('iomdms.route_assignments')->where('assign_id', $key)
                        ->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->firstOrFail();
                    $this->assertStructuralEdit($savedRoute->route_id);
                    if (($entry['expected']['route'] ?? null) !== $savedRoute->version
                        || ($entry['expected']['assignment'] ?? null) !== $savedAssignment->version) {
                        throw ValidationException::withMessages(['routes' => 'A Proposed route changed. Reload before saving.']);
                    }
                } elseif (isset($entry['expected'])) {
                    throw ValidationException::withMessages(['routes' => 'New routes cannot carry saved-route versions.']);
                }
                $driverId = strtolower($entry['driver_id']);
                $vehicleId = strtolower($entry['vehicle_id']);
                $driver = $drivers[$driverId] ?? null;
                if ($driver === null || $driver['vehicle_id'] !== $vehicleId) {
                    throw ValidationException::withMessages(['drivers' => 'Select distinct eligible Drivers and their registered available vehicles.']);
                }
                $name = $this->names->resolve(trim($entry['route_name']), (bool) $entry['name_automatic'], $zone->zone_name,
                    $period['start'], $knownNames, $routeCount + $position);
                $knownNames[] = $name;
                $workerIds = array_values(array_map(strtolower(...), $entry['worker_ids']));
                $points = [self::COMPANY];
                foreach ($workerIds as $workerId) {
                    $points[] = ['latitude' => (float) $available[$workerId]['latitude'], 'longitude' => (float) $available[$workerId]['longitude']];
                }
                $evidence = app(RouteOptimizationEvidence::class)->savedState($workerIds, $points);
                if ($evidence['planned_dist_km'] === null || $evidence['estimated_duration_min'] === null) {
                    throw ValidationException::withMessages(['routes' => 'Recalculate and review road distance for every route before saving.']);
                }
                $prepared[] = ['key' => $key, 'route_id' => $existing['route_id'] ?? (string) Str::uuid(),
                    'assignment_id' => $existing['assignment_id'] ?? (string) Str::uuid(), 'existing' => $existing !== null,
                    'name' => $name, 'driver_id' => $driverId, 'vehicle_id' => $vehicleId,
                    'worker_ids' => $workerIds, 'evidence' => $evidence];
            }
            $oldStops = DB::table('iomdms.route_stops')->whereIn('route_id', array_column($editable, 'route_id'))
                ->orderBy('stop_id')->lockForUpdate()->get()->keyBy('outside_worker_id');
            foreach ($prepared as $route) {
                $values = ['route_id' => $route['route_id'], 'zone_id' => $zoneId, 'route_name' => $route['name'],
                    'status' => 'proposed', 'optimization_status' => $route['evidence']['optimization_status'],
                    'estimated_duration_min' => $route['evidence']['estimated_duration_min']];
                if ($route['existing']) {
                    DB::table('iomdms.routes')->where('route_id', $route['route_id'])->update($values);
                } else {
                    DB::table('iomdms.routes')->insert($values);
                }
                $assignment = ['assign_id' => $route['assignment_id'], 'route_id' => $route['route_id'],
                    'delivery_staff_id' => $route['driver_id'], 'vehicle_id' => $route['vehicle_id'],
                    'schedule_date' => $period['start'], 'status' => 'scheduled',
                    'planned_dist_km' => $route['evidence']['planned_dist_km']];
                if ($route['existing']) {
                    DB::table('iomdms.route_assignments')->where('assign_id', $route['assignment_id'])->update($assignment);
                } else {
                    DB::table('iomdms.route_assignments')->insert($assignment);
                }
            }
            if ($oldStops->isNotEmpty()) {
                DB::table('iomdms.route_stops')->whereIn('stop_id', $oldStops->pluck('stop_id'))->update(['stop_sequence' => null]);
            }
            foreach ($prepared as $route) {
                foreach ($route['worker_ids'] as $position => $workerId) {
                    $stop = $oldStops->get($workerId);
                    if ($stop !== null) {
                        DB::table('iomdms.route_stops')->where('stop_id', $stop->stop_id)
                            ->update(['route_id' => $route['route_id'], 'stop_sequence' => $position + 1]);
                    } else {
                        DB::table('iomdms.route_stops')->insert(['route_id' => $route['route_id'],
                            'outside_worker_id' => $workerId, 'stop_sequence' => $position + 1]);
                    }
                }
                DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => 'routes',
                    'entity_id' => $route['route_id'], 'action' => $route['existing'] ? 'route.updated' : 'route.created',
                    'old_values' => $route['existing'] ? json_encode($editable[$route['key']], JSON_THROW_ON_ERROR) : null,
                    'new_values' => json_encode(['name' => $route['name'], 'driver_id' => $route['driver_id'],
                        'vehicle_id' => $route['vehicle_id'], 'worker_ids' => $route['worker_ids']], JSON_THROW_ON_ERROR)]);
            }

            return array_column($prepared, 'assignment_id');
        }, 3);
    }

    public function update(Request $request, string $assignment): string
    {
        return $this->persist($request, $assignment);
    }

    /**
     * @return array{assignment: stdClass, expected: array{route: string, assignment: string}, ready: bool,
     *     stocks: list<array{stock_id: string, outside_worker_id: string, worker_name: string, employee_code: string,
     *     net_type_id: string, type_name: string, week_start_date: string, planned_quantity: int, item_count: int, status: string, ready: bool}>}
     */
    public function approvalContext(Request $request, string $id): array
    {
        $saved = $this->show($request, $id, withHistory: false);
        $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $id)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
        $route = DB::table('iomdms.routes')->where('route_id', $assignment->route_id)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
        $assignments = DB::table('iomdms.route_assignments')->where('route_id', $route->route_id)->get();
        RouteLifecycleRules::authorizeTransition($route->status, 'approve', $assignments->all(), $this->protectedAssignments()->where('p.route_id', $route->route_id)->exists());
        if ($assignments->count() !== 1 || $assignment->status !== 'scheduled') {
            throw ValidationException::withMessages(['lifecycle' => 'Routes with multiple or inactive journey assignments require separate review.']);
        }
        $stocks = DB::table('iomdms.stocks as stock')->join('iomdms.system_users as worker', 'worker.user_id', '=', 'stock.outside_worker_id')
            ->join('iomdms.company_staff as staff', 'staff.user_id', '=', 'worker.user_id')
            ->leftJoin('iomdms.net_types as net', 'net.net_type_id', '=', 'stock.net_type_id')
            ->whereIn('stock.outside_worker_id', $saved['workers']->pluck('user_id'))->whereDate('stock.week_start_date', $assignment->schedule_date)
            ->where('stock.status', '<>', 'cancelled')->select('stock.*', 'worker.name as worker_name', 'staff.employee_code', 'net.type_name')
            ->selectRaw('(SELECT count(*) FROM iomdms.stock_items item WHERE item.stock_id = stock.stock_id) AS item_count')
            ->selectRaw('(SELECT count(*) FROM iomdms.stock_items item WHERE item.stock_id = stock.stock_id AND item.net_type_id = stock.net_type_id) AS matching_count')
            ->selectRaw("CASE WHEN EXISTS (SELECT 1 FROM iomdms.stock_handovers handover WHERE handover.stock_id = stock.stock_id)
                OR EXISTS (SELECT 1 FROM iomdms.stock_items item WHERE item.stock_id = stock.stock_id AND (item.status <> 'planned' OR item.progress_percent <> 0))
                OR EXISTS (SELECT 1 FROM iomdms.stock_item_discrepancies discrepancy JOIN iomdms.stock_items item ON item.item_id = discrepancy.stock_item_id WHERE item.stock_id = stock.stock_id)
                THEN 1 ELSE 0 END AS protected_history")
            ->get()->keyBy('outside_worker_id');
        $collectionStops = array_column(app(UpcomingRouteStops::class)->forZone($route->zone_id, $assignment->schedule_date), null, 'user_id');
        $ordered = [];
        foreach ($saved['workers'] as $worker) {
            $stock = $stocks->get($worker->user_id);
            if ($stock === null && array_sum(array_column($collectionStops[$worker->user_id]['collecting'] ?? [], 'quantity')) > 0) {
                continue;
            }
            if ($stock === null || $stock->net_type_id === null) {
                throw ValidationException::withMessages(['stock' => 'A saved stop has no valid stock plan for this delivery week. Edit the Proposed route first.']);
            }
            if ((int) $stock->protected_history !== 0) {
                throw ValidationException::withMessages(['stock' => 'A route stock has protected custody, manufacturing or discrepancy history and requires separate review.']);
            }
            $ordered[] = [
                'stock_id' => $stock->stock_id, 'outside_worker_id' => $stock->outside_worker_id, 'worker_name' => $stock->worker_name,
                'employee_code' => $stock->employee_code, 'net_type_id' => $stock->net_type_id, 'type_name' => $stock->type_name,
                'week_start_date' => $stock->week_start_date, 'planned_quantity' => (int) $stock->planned_quantity, 'item_count' => (int) $stock->item_count,
                'status' => $stock->status, 'ready' => RouteLifecycleRules::stockReadyForApproval($stock->status, (int) $stock->planned_quantity, (int) $stock->item_count, (int) $stock->matching_count),
            ];
        }

        return ['assignment' => $saved['assignment'], 'expected' => ['route' => $route->version, 'assignment' => $assignment->version],
            'stocks' => $ordered, 'ready' => $saved['workers']->isNotEmpty() && collect($ordered)->every(fn (array $stock): bool => $stock['ready'])];
    }

    public function assignApprovalNets(Request $request, string $id): void
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $data = RoutePlanInput::approval($request, assigning: true);
        DB::transaction(function () use ($request, $id, $data): void {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = $this->actor($request);
            $zone = $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zone !== null, 403);
            $this->access->actor($request, lock: true);
            $candidate = $this->assignments($zone)->where('a.assign_id', $id)->first();
            abort_if($candidate === null, 404);
            DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->lockForUpdate()->firstOrFail();
            DB::table('iomdms.route_assignments')->where('route_id', $candidate->route_id)->orderBy('assign_id')->lockForUpdate()->get();
            $context = $this->approvalContext($request, $id);
            if ($data['expected'] !== $context['expected']) {
                throw ValidationException::withMessages(['expected' => 'This route or Driver assignment changed. Reopen approval and review the saved stops.']);
            }
            $stock = collect($context['stocks'])->firstWhere('stock_id', strtolower($data['stock_id']));
            abort_if($stock === null, 404);
            $copy = RoutePlanInput::withPayload($request, ['confirmed' => true, 'expected' => $data['stock_expected']]);
            $this->weeks->assign($copy, $stock['stock_id']);
        }, 3);
    }

    /** @return Collection<int, stdClass> */
    public function assertStructuralEdit(string $route, bool $lock = true): Collection
    {
        if (DB::table('iomdms.routes')->where('route_id', $route)->value('status') !== 'proposed') {
            throw ValidationException::withMessages(['route' => 'Only Proposed routes can be structurally edited.']);
        }
        $query = DB::table('iomdms.route_assignments')->where('route_id', $route)->orderBy('assign_id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $assignments = $query->get();
        $dependencies = false;
        foreach ($assignments as $assignment) {
            foreach (RouteLifecycleRules::DEPENDENT_TABLES as $table) {
                $dependencies = $dependencies || DB::table('iomdms.'.$table)->where('route_assignment_id', $assignment->assign_id)->exists();
            }
        }
        RouteLifecycleRules::authorizeStructuralEdit('proposed', $assignments->all(), $dependencies);

        return $assignments;
    }

    /** @return array<string, mixed> */
    public function editContext(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $saved = $this->show($request, $id, withHistory: false);
        $this->assertStructuralEdit($saved['assignment']->route_id, lock: false);
        $assignment = DB::table('iomdms.route_assignments')->where('assign_id', $id)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
        $route = DB::table('iomdms.routes')->where('route_id', $assignment->route_id)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
        $start = CarbonImmutable::parse($assignment->schedule_date);

        return ['assignment' => $saved['assignment'], 'expected' => ['route' => $route->version, 'assignment' => $assignment->version],
            'route_name' => $route->route_name, 'driver_id' => $assignment->delivery_staff_id, 'schedule_date' => $assignment->schedule_date,
            'worker_ids' => $saved['workers']->pluck('user_id')->all(),
            'period' => ['start' => $start->toDateString(), 'end' => $start->addWeek()->toDateString()],
            'canPlan' => $start->greaterThanOrEqualTo(app(BusinessClock::class)->today()) && $this->covered($actor, $route->zone_id, $assignment->schedule_date),
            'workers' => $this->workers($actor, $assignment->schedule_date, $id), 'drivers' => $this->drivers($actor, $assignment->schedule_date, $id)];
    }

    private function persist(Request $request, ?string $editing = null): string
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $data = RoutePlanInput::validate($request, $editing !== null);

        return DB::transaction(function () use ($request, $data, $editing): string {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $actor = $this->actor($request);
            $zoneId = $this->workforce->lockCurrentZoneId($actor->getKey(), app(BusinessClock::class)->today());
            abort_unless($zoneId !== null && $this->access->currentAssignments($actor)->where('zone_id', $zoneId)->exists(), 403);
            $actor = $this->access->actor($request, lock: true);
            $zone = DB::table('iomdms.zones')->where('zone_id', $zoneId)->firstOrFail();
            $period = $this->weeks->upcoming(app(BusinessClock::class)->today());
            if ($editing === null) {
                RoutePlanInput::deliveryDate($data['schedule_date'], $period);
            }
            $oldRoute = null;
            $oldAssignment = null;
            $oldStops = collect();
            if ($editing !== null) {
                $routeId = DB::table('iomdms.route_assignments')->where('assign_id', $editing)->value('route_id');
                $oldRoute = DB::table('iomdms.routes')->where('route_id', $routeId)->where('zone_id', $zoneId)
                    ->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->first();
                abort_if($oldRoute === null, 404);
                $assignments = $this->assertStructuralEdit($oldRoute->route_id);
                if ($assignments->count() !== 1) {
                    throw ValidationException::withMessages(['route' => 'Routes with multiple journey assignments require separate review.']);
                }
                $oldAssignment = DB::table('iomdms.route_assignments')->where('assign_id', $editing)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
                if ($oldRoute->version !== ($data['expected']['route'] ?? null) || $oldAssignment->version !== ($data['expected']['assignment'] ?? null)) {
                    throw ValidationException::withMessages(['expected' => 'This route or Driver assignment changed. Reload before saving.']);
                }
                if ($oldAssignment->schedule_date !== $data['schedule_date']) {
                    throw ValidationException::withMessages(['schedule_date' => 'Editing cannot move an existing stock allocation into another week.']);
                }
                $start = CarbonImmutable::parse($oldAssignment->schedule_date);
                if ($start->lessThan(app(BusinessClock::class)->today())) {
                    throw ValidationException::withMessages(['schedule_date' => 'Historical delivery schedules cannot be structurally edited.']);
                }
                $period = ['start' => $start->toDateString(), 'end' => $start->addWeek()->toDateString()];
                $oldStops = DB::table('iomdms.route_stops')->where('route_id', $oldRoute->route_id)->orderBy('stop_sequence')->lockForUpdate()->get();
            }
            if (! $this->covered($actor, $zoneId, $period['start'])) {
                throw ValidationException::withMessages(['schedule_date' => 'Your zone assignment must cover the complete delivery week without conflicts.']);
            }
            DB::table('iomdms.delivery_staff')->where('user_id', $data['driver_id'])->lockForUpdate()->first();
            User::query()->whereKey($data['driver_id'])->sharedLock()->first();
            DB::table('iomdms.company_staff')->where('user_id', $data['driver_id'])->sharedLock()->first();
            DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $data['driver_id'])->orderBy('leave_request_id')->sharedLock()->get();
            $vehicle = DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $data['driver_id'])->lockForUpdate()->first();
            $driver = collect($this->drivers($actor, $period['start'], $editing))->firstWhere('user_id', $data['driver_id']);
            if ($driver === null || $vehicle === null || $vehicle->vehicle_id !== $driver['vehicle_id']) {
                throw ValidationException::withMessages(['driver_id' => 'Select a verified zone Driver with an available registered vehicle and no leave or scheduling conflict.']);
            }
            if (isset($data['expected_vehicle_id']) && $data['expected_vehicle_id'] !== $vehicle->vehicle_id) {
                throw ValidationException::withMessages(['driver_id' => 'The registered vehicle changed. Review and optimize again.']);
            }
            $orderedLocks = array_values(array_unique([...$data['worker_ids'], ...$oldStops->pluck('outside_worker_id')->all()]));
            sort($orderedLocks, SORT_STRING);
            foreach ($orderedLocks as $id) {
                abort_unless($this->workforce->lockAllocationWorker($id) === $zoneId, 404);
                User::query()->whereKey($id)->sharedLock()->first();
                DB::table('iomdms.company_staff')->where('user_id', $id)->sharedLock()->first();
            }
            DB::table('iomdms.stocks')->whereIn('outside_worker_id', $orderedLocks)->whereDate('week_start_date', $period['start'])->orderBy('stock_id')->sharedLock()->get();
            $eligible = array_column($this->workers($actor, $period['start'], $editing), 'user_id');
            if (array_diff($data['worker_ids'], $eligible) !== []) {
                throw ValidationException::withMessages(['worker_ids' => 'Select verified zone Workers with valid GPS and planned stock quantities for this week, not already scheduled on another route.']);
            }
            $selectedStocks = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $data['worker_ids'])->whereDate('week_start_date', $period['start'])->where('status', '<>', 'cancelled')->get();
            if (isset($data['stock_expected'])) {
                $versions = DB::table('iomdms.stocks')->whereIn('stock_id', $selectedStocks->pluck('stock_id'))->select('stock_id', 'outside_worker_id')->selectRaw('xmin::text AS version')->get()->keyBy('outside_worker_id');
                $expectedIds = array_map(strtolower(...), array_column($data['stock_expected'], 'outside_worker_id'));
                sort($expectedIds);
                $workerIds = $data['worker_ids'];
                sort($workerIds);
                if ($expectedIds !== $workerIds) {
                    throw ValidationException::withMessages(['stock_expected' => 'Review the complete stock allocation before saving.']);
                }
                foreach ($data['stock_expected'] as $expectedStock) {
                    $actual = $versions->get(strtolower($expectedStock['outside_worker_id']));
                    if ($actual === null || $actual->stock_id !== strtolower($expectedStock['stock_id']) || $actual->version !== $expectedStock['version']) {
                        throw ValidationException::withMessages(['stock_expected' => 'A Worker stock changed after optimization. Refresh and review before saving.']);
                    }
                }
            }
            foreach ($selectedStocks as $stock) {
                $this->weeks->capacity($stock->outside_worker_id, $stock->net_type_id, $period['start'], (int) $stock->planned_quantity, $stock->stock_id);
            }
            if ($editing !== null) {
                $stocks = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $orderedLocks)->whereDate('week_start_date', $period['start'])->where('status', '<>', 'cancelled')->get();
                if (DB::table('iomdms.stock_handovers')->whereIn('stock_id', $stocks->pluck('stock_id'))->exists()
                    || DB::table('iomdms.stock_items')->whereIn('stock_id', $stocks->pluck('stock_id'))->where(fn (Builder $items) => $items->where('status', '<>', 'planned')->orWhere('progress_percent', '<>', 0))->exists()
                    || DB::table('iomdms.stock_item_discrepancies')->join('iomdms.stock_items as item', 'item.item_id', '=', 'stock_item_discrepancies.stock_item_id')->whereIn('item.stock_id', $stocks->pluck('stock_id'))->exists()) {
                    throw ValidationException::withMessages(['worker_ids' => 'These stocks have custody or discrepancy history. Their route allocation cannot be changed.']);
                }
                foreach ($stocks->whereIn('outside_worker_id', $data['worker_ids']) as $stock) {
                    $qualification = DB::table('iomdms.worker_qualifications')->where('outside_worker_id', $stock->outside_worker_id)->where('net_type_id', $stock->net_type_id)->sharedLock()->first();
                    if ($qualification === null || $qualification->status !== 'qualified' || $qualification->weekly_capacity < $stock->planned_quantity
                        || DB::table('iomdms.net_types')->where('net_type_id', $stock->net_type_id)->sharedLock()->value('status') !== 'active') {
                        throw ValidationException::withMessages(['worker_ids' => 'Review Worker qualifications, NET type and weekly capacity before editing this route.']);
                    }
                }
            }
            $routeId = $oldRoute->route_id ?? (string) Str::uuid();
            $assignmentId = $editing ?? (string) Str::uuid();
            $names = $this->zoneNames($zoneId);
            if ($oldRoute !== null) {
                $names = array_values(array_filter($names, fn (string $name): bool => $name !== $oldRoute->route_name));
            }
            $name = $this->names->resolve($data['route_name'], $data['name_automatic'], $zone->zone_name, $period['start'], $names, $this->scheduledRouteCount($zoneId, $period['start']));
            if ($oldRoute !== null && $oldRoute->route_name === $name && $oldStops->pluck('outside_worker_id')->all() === $data['worker_ids']
                && $oldAssignment->delivery_staff_id === $data['driver_id'] && $oldAssignment->vehicle_id === $vehicle->vehicle_id) {
                return $assignmentId;
            }
            $byId = array_column($this->workers($actor, $period['start'], $editing), null, 'user_id');
            $points = [self::COMPANY];
            foreach ($data['worker_ids'] as $workerId) {
                $points[] = ['latitude' => (float) $byId[$workerId]['latitude'], 'longitude' => (float) $byId[$workerId]['longitude']];
            }
            $evidence = app(RouteOptimizationEvidence::class)->savedState($data['worker_ids'], $points);
            $route = ['route_id' => $routeId, 'zone_id' => $zoneId, 'route_name' => $name, 'status' => 'proposed',
                'optimization_status' => $evidence['optimization_status'], 'estimated_duration_min' => $evidence['estimated_duration_min']];
            if ($oldRoute === null) {
                DB::table('iomdms.routes')->insert($route);
            } else {
                if ($oldStops->pluck('outside_worker_id')->all() === $data['worker_ids']) {
                    $route['optimization_status'] = $oldRoute->optimization_status;
                    $route['estimated_duration_min'] = $oldRoute->estimated_duration_min;
                    $evidence['planned_dist_km'] = $oldAssignment->planned_dist_km;
                }
                DB::table('iomdms.routes')->where('route_id', $routeId)->update($route);
                DB::table('iomdms.route_stops')->where('route_id', $routeId)->whereNotIn('outside_worker_id', $data['worker_ids'])->delete();
                DB::table('iomdms.route_stops')->where('route_id', $routeId)->update(['stop_sequence' => null]);
            }
            $stops = [];
            foreach ($data['worker_ids'] as $index => $worker) {
                $existing = $oldStops->firstWhere('outside_worker_id', $worker);
                if ($existing !== null) {
                    DB::table('iomdms.route_stops')->where('stop_id', $existing->stop_id)->update(['stop_sequence' => $index + 1]);
                } else {
                    $stops[] = ['route_id' => $routeId, 'outside_worker_id' => $worker, 'stop_sequence' => $index + 1];
                }
            }
            if ($stops !== []) {
                DB::table('iomdms.route_stops')->insert($stops);
            }
            $assignment = ['assign_id' => $assignmentId, 'route_id' => $routeId, 'delivery_staff_id' => $data['driver_id'],
                'vehicle_id' => $vehicle->vehicle_id, 'schedule_date' => $period['start'], 'status' => 'scheduled', 'planned_dist_km' => $evidence['planned_dist_km']];
            if ($editing === null) {
                DB::table('iomdms.route_assignments')->insert($assignment);
            } else {
                DB::table('iomdms.route_assignments')->where('assign_id', $assignmentId)->update($assignment);
            }
            foreach ([['routes', $routeId, 'route.created', $route], ['route_stops', $routeId, 'route.stops_updated', ['worker_ids' => $data['worker_ids']]], ['route_assignments', $assignmentId, 'journey.created', $assignment]] as [$entity, $id, $action, $values]) {
                $before = $editing === null ? null : match ($entity) {
                    'routes' => (array) $oldRoute,
                    'route_stops' => ['stops' => $oldStops->all()],
                    default => (array) $oldAssignment,
                };
                DB::table('iomdms.audit_logs')->insert(['actor_user_id' => $actor->getKey(), 'entity_type' => $entity, 'entity_id' => $id, 'action' => $editing === null ? $action : str_replace('.created', '.updated', $action), 'old_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR), 'new_values' => json_encode($values, JSON_THROW_ON_ERROR)]);
            }

            return $assignmentId;
        }, 3);
    }

    public function transition(Request $request, string $id, string $action): void
    {
        app(BusinessClock::class)->assertWritable();
        $this->requireSupervisor($request);
        $approval = $action === 'approve' ? RoutePlanInput::approval($request) : null;
        $data = $request->validate(['reason' => [$action === 'cancel' ? 'required' : 'nullable', 'string', 'max:1000']]);
        $reason = trim($data['reason'] ?? '');
        if ($action === 'cancel' && $reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a cancellation reason.']);
        }
        DB::transaction(function () use ($request, $id, $action, $reason, $approval): void {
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
            $route = DB::table('iomdms.routes')->where('route_id', $candidate->route_id)->where('zone_id', $zone)->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->firstOrFail();
            $assignments = DB::table('iomdms.route_assignments')->where('route_id', $route->route_id)->orderBy('assign_id')->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->get();
            RouteLifecycleRules::authorizeTransition($route->status, $action, $assignments->all(),
                $this->protectedAssignments()->where('p.route_id', $route->route_id)->exists());
            if ($action === 'approve') {
                $target = $assignments->firstWhere('assign_id', $id);
                if ($assignments->count() !== 1 || $target === null || $route->version !== $approval['expected']['route'] || $target->version !== $approval['expected']['assignment']) {
                    throw ValidationException::withMessages(['expected' => 'This route or Driver assignment changed. Reopen approval and review the saved stops.']);
                }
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
                    foreach ($stops->pluck('outside_worker_id')->sort()->values() as $workerId) {
                        abort_unless($this->workforce->lockAllocationWorker($workerId) === $zone, 404);
                        User::query()->whereKey($workerId)->sharedLock()->firstOrFail();
                        DB::table('iomdms.company_staff')->where('user_id', $workerId)->sharedLock()->first();
                    }
                    $stocks = DB::table('iomdms.stocks')->whereIn('outside_worker_id', $stops->pluck('outside_worker_id'))->whereDate('week_start_date', $assignment->schedule_date)
                        ->where('status', '<>', 'cancelled')->orderBy('stock_id')->lockForUpdate()->get();
                    foreach ($stocks as $stock) {
                        DB::table('iomdms.net_types')->where('net_type_id', $stock->net_type_id)->sharedLock()->first();
                        $this->weeks->capacity($stock->outside_worker_id, $stock->net_type_id, $assignment->schedule_date, (int) $stock->planned_quantity, $stock->stock_id);
                    }
                    $eligible = array_column($this->workers($actor, $assignment->schedule_date, $assignment->assign_id, requireNets: true), 'user_id');
                    $collecting = array_column(array_filter(app(UpcomingRouteStops::class)->forZone($zone, $assignment->schedule_date),
                        fn (array $stop): bool => array_sum(array_column($stop['collecting'], 'quantity')) > 0), 'user_id');
                    $stockWorkers = $stocks->pluck('outside_worker_id')->all();
                    $eligible = array_values(array_unique([...$eligible, ...array_diff($collecting, $stockWorkers)]));
                    if ($stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())
                        || array_diff($stops->pluck('outside_worker_id')->all(), $eligible) !== []) {
                        throw ValidationException::withMessages(['lifecycle' => 'Every route stock requires its complete individual NET assignment. Review Worker eligibility, GPS and scheduling before approval.']);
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
        $period = $this->weeks->upcoming(app(BusinessClock::class)->today());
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
            'worker_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'worker_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'assignment_id' => ['nullable', 'uuid'],
            'editing_assignment_id' => ['nullable', 'uuid', 'prohibits:assignment_id'],
            'planning_mode' => ['nullable', 'in:stops'],
        ]);
        $unexpected = array_diff(array_keys($request->except('_token')), ['worker_ids', 'assignment_id', 'editing_assignment_id', 'planning_mode']);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, 'This field is not accepted.'));
        }
        $ids = array_map(strtolower(...), $data['worker_ids']);
        $zone = $this->zone($actor);
        abort_if($zone === null, 403);
        if (($data['planning_mode'] ?? null) === 'stops') {
            $period = $this->weeks->upcoming(app(BusinessClock::class)->today());
            $routes = $this->planningRoutes($zone->zone_id, $period['start']);
            $lockedIds = array_unique(array_merge(...array_map(fn (array $route): array => $route['worker_ids'],
                array_values(array_filter($routes, fn (array $route): bool => ! $route['editable'])))));
            $workers = array_values(array_filter(app(UpcomingRouteStops::class)->forZone($zone->zone_id, $period['start']),
                fn (array $worker): bool => ! in_array($worker['user_id'], $lockedIds, true)));
        } elseif (isset($data['editing_assignment_id'])) {
            $context = $this->editContext($request, $data['editing_assignment_id']);
            $workers = $context['workers'];
        } elseif (isset($data['assignment_id'])) {
            $saved = $this->show($request, $data['assignment_id'], withHistory: false);
            $workers = $saved['workers']->map(fn (stdClass $worker): array => get_object_vars($worker))->values()->all();
            if (array_column($workers, 'user_id') !== $ids || DB::table('iomdms.outside_workers')->whereIn('user_id', $ids)->where('zone_id', $zone->zone_id)->count() !== count($ids)) {
                throw ValidationException::withMessages(['worker_ids' => 'Use the saved stop sequence for this zone route.']);
            }
        } else {
            $workers = $this->workers($actor, $this->weeks->upcoming(app(BusinessClock::class)->today())['start']);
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
            ? DB::table('iomdms.zones')->where('zone_id', $id)->first(['zone_id', 'zone_name']) : null;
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
    private function workers(User $actor, string $date, ?string $exclude = null, bool $requireNets = false): array
    {
        return array_values($this->access->verifiedAccounts($this->access->query($actor)->where('system_users.role', UserRole::Worker->value)
            ->join('iomdms.stocks as stock', 'stock.outside_worker_id', '=', 'system_users.user_id')
            ->whereDate('stock.week_start_date', $date)->whereNotNull('stock.net_type_id')
            ->where(function (EloquentBuilder $stock) use ($requireNets): void {
                $stock->where(fn (EloquentBuilder $assigned) => $assigned->where('stock.status', 'nets_assigned')
                    ->whereRaw('(SELECT count(*) FROM iomdms.stock_items item WHERE item.stock_id = stock.stock_id) = stock.planned_quantity'));
                if (! $requireNets) {
                    $stock->orWhere(fn (EloquentBuilder $planned) => $planned->where('stock.status', 'planned')
                        ->whereNotExists(fn (Builder $items) => $items->from('iomdms.stock_items as item')->whereColumn('item.stock_id', 'stock.stock_id')));
                }
            })
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.stock_items as item')->whereColumn('item.stock_id', 'stock.stock_id')->whereColumn('item.net_type_id', '<>', 'stock.net_type_id'))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.stock_items as item')->whereColumn('item.stock_id', 'stock.stock_id')
                ->where(fn (Builder $activity) => $activity->where('item.status', '<>', 'planned')->orWhere('item.progress_percent', '<>', 0)))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.stock_handovers as handover')->whereColumn('handover.stock_id', 'stock.stock_id'))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.stock_item_discrepancies as discrepancy')->join('iomdms.stock_items as item', 'item.item_id', '=', 'discrepancy.stock_item_id')->whereColumn('item.stock_id', 'stock.stock_id'))
            ->whereExists(fn (Builder $q) => $q->from('iomdms.worker_qualifications as skill')->join('iomdms.net_types as net', 'net.net_type_id', '=', 'skill.net_type_id')
                ->whereColumn('skill.outside_worker_id', 'stock.outside_worker_id')->whereColumn('skill.net_type_id', 'stock.net_type_id')
                ->where('skill.status', 'qualified')->where('net.status', 'active')->whereColumn('skill.weekly_capacity', '>=', 'stock.planned_quantity'))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.route_stops as stop')->join('iomdms.route_assignments as a', 'a.route_id', '=', 'stop.route_id')
                ->whereColumn('stop.outside_worker_id', 'system_users.user_id')->whereDate('a.schedule_date', $date)->where('a.status', '<>', 'cancelled')
                ->when($exclude !== null, fn (Builder $q) => $q->where('a.assign_id', '<>', $exclude)))
            ->addSelect('stock.planned_quantity')->orderBy('system_users.name')->orderBy('system_users.user_id'))
            ->map(fn (User $worker): array => ['user_id' => $worker->getKey(), 'name' => $worker->name,
                'employee_code' => $worker->getAttribute('employee_code'), 'latitude' => $worker->getAttribute('latitude'),
                'longitude' => $worker->getAttribute('longitude'), 'net_count' => (int) $worker->getAttribute('planned_quantity')])->all());
    }

    /** @return list<array<string, mixed>> */
    /** @param list<string> $alsoExclude
     * @return list<array<string, mixed>>
     */
    private function drivers(User $actor, string $date, ?string $exclude = null, array $alsoExclude = []): array
    {
        return array_values($this->access->verifiedAccounts($this->access->query($actor)->where('system_users.role', UserRole::Driver->value)->where('vehicle.status', 'available')
            ->whereRaw("btrim(driver_profile.licence_no) <> ''")
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.driver_leave_requests as leave')->whereColumn('leave.delivery_staff_id', 'system_users.user_id')
                ->where('leave.status', 'approved')->whereDate('leave.start_date', '<=', $date)->whereDate('leave.end_date', '>=', $date))
            ->whereNotExists(fn (Builder $q) => $q->from('iomdms.route_assignments as a')->where('a.status', '<>', 'cancelled')
                ->when($exclude !== null, fn (Builder $q) => $q->where('a.assign_id', '<>', $exclude))
                ->when($alsoExclude !== [], fn (Builder $q) => $q->whereNotIn('a.assign_id', $alsoExclude))
                ->where(fn (Builder $resource) => $resource->whereColumn('a.delivery_staff_id', 'system_users.user_id')->orWhereColumn('a.vehicle_id', 'vehicle.vehicle_id'))
                ->where(fn (Builder $time) => $time->whereDate('a.schedule_date', $date)->orWhere('a.status', 'in_progress')))
            ->addSelect('vehicle.vehicle_id')->orderBy('system_users.name')->orderBy('system_users.user_id'))
            ->map(fn (User $driver): array => ['user_id' => $driver->getKey(), 'name' => $driver->name,
                'vehicle_id' => $driver->getAttribute('vehicle_id'), 'vehicle_number' => $driver->getAttribute('vehicle_number')])->all());
    }
}
