<?php

namespace App\Http\Controllers;

use App\Actions\StaffOnboarding;
use App\Distribution\DriverAvailability;
use App\Distribution\DriverAvailabilityLookup;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class JourneyAssignmentController extends Controller
{
    private const STATUSES = ['scheduled', 'in_progress', 'completed', 'cancelled'];

    private const PROTECTED_FIELDS = ['driver_agreement_id', 'started_at', 'finished_at', 'planned_dist_km', 'actual_dist_km', 'payable_dist_km', 'dist_confirmed_at', 'dist_confirmed_by'];

    public function __construct(private DriverAvailabilityLookup $availability) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $supervisor = $actor->supportedRole() === UserRole::Supervisor;
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:180'], 'zone_id' => ['nullable', 'uuid'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', Rule::in(self::STATUSES)],
        ]);
        $zones = $this->zones($actor)->orderBy('zone_name')->orderBy('zone_id')->get(['zone_id', 'zone_name']);
        $filters = ['search' => $data['search'] ?? '', 'zone_id' => strtolower($data['zone_id'] ?? ''), 'date' => $data['date'] ?? '', 'status' => $data['status'] ?? ''];
        $journeys = DB::table('iomdms.route_assignments as a')
            ->join('iomdms.routes as r', 'r.route_id', '=', 'a.route_id')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->join('iomdms.vehicles as v', 'v.vehicle_id', '=', 'a.vehicle_id')
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'a.delivery_staff_id')
            ->when($supervisor, fn (Builder $q) => $q->whereIn('r.zone_id', $this->assignments($actor)->select('zone_id')))
            ->when($filters['zone_id'] !== '', fn (Builder $q) => $q->where('r.zone_id', $filters['zone_id']))
            ->when($filters['date'] !== '', fn (Builder $q) => $q->where('a.schedule_date', $filters['date']))
            ->when($filters['status'] !== '', fn (Builder $q) => $q->where('a.status', $filters['status']))
            ->when($filters['search'] !== '', function (Builder $q) use ($filters): void {
                $needle = '%'.addcslashes($filters['search'], '\%_').'%';
                $q->where(fn (Builder $match) => $match->where('r.route_name', 'ilike', $needle)->orWhere('z.zone_name', 'ilike', $needle)
                    ->orWhere('u.name', 'ilike', $needle)->orWhere('v.number', 'ilike', $needle));
            })
            ->select('a.assign_id', 'a.route_id', 'a.delivery_staff_id', 'a.schedule_date', 'a.status', 'r.route_name', 'z.zone_name', 'z.delivery_day', 'v.number as vehicle_number', 'u.name as driver_name')
            ->selectRaw('(select count(*) from iomdms.route_stops s where s.route_id = r.route_id) as stop_count')
            ->when($supervisor, fn (Builder $q) => $q->selectRaw('a.xmin::text as version'))
            ->orderByDesc('a.schedule_date')->orderBy('a.assign_id')->paginate(15)->withQueryString();
        if (! $zones->contains('zone_id', $filters['zone_id'])) {
            $filters['zone_id'] = '';
        }

        $routes = $supervisor ? DB::table('iomdms.routes as r')->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->whereIn('r.zone_id', $this->assignments($actor)->select('zone_id'))->where('r.status', 'proposed')
            ->orderBy('r.route_name')->orderBy('r.route_id')->get(['r.route_id', 'r.route_name', 'z.zone_name', 'z.delivery_day'])
            ->filter(fn (stdClass $route): bool => $this->ready($route->route_id, false))->values() : [];

        return Inertia::render($supervisor ? 'supervisor/journeys' : 'manager/journeys', [
            'journeys' => $journeys, 'routes' => $routes, 'zones' => $zones, 'filters' => $filters, 'today' => now()->toDateString(),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['route_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'], 'assignment' => ['nullable', 'uuid']]);
        $route = $this->route($request->user(), $data['route_id'], false);
        $exclude = $data['assignment'] ?? null;
        if ($exclude !== null) {
            abort_unless(DB::table('iomdms.route_assignments')->where('assign_id', $exclude)->where('route_id', $route->route_id)->exists(), 404);
        }
        $this->assertRouteAndDate($route, $data['date'], false);
        $drivers = $this->driverRecords()->where('d.zone_id', $route->zone_id)->leftJoin('iomdms.vehicles as v', 'v.owner_delivery_staff_id', '=', 'd.user_id')
            ->orderBy('u.name')->orderBy('d.user_id')->get(['d.user_id', 'u.name', 'v.vehicle_id', 'v.number', 'v.status'])
            ->map(function (stdClass $driver) use ($route, $data, $exclude): array {
                $availability = $this->availability->forDate($driver->user_id, $data['date']);
                $reason = match (true) {
                    $availability !== DriverAvailability::Available => 'Driver availability is '.$availability->value.'.',
                    $driver->vehicle_id === null => 'Driver has no registered vehicle.',
                    $driver->status !== 'available' => 'Owned vehicle is unavailable.',
                    $this->conflicts($route->route_id, $driver->user_id, $driver->vehicle_id, $data['date'], $exclude) => 'The route, Driver or vehicle has a scheduling conflict.',
                    default => null,
                };

                return ['id' => $driver->user_id, 'name' => $driver->name, 'number' => $driver->number,
                    'vehicleStatus' => $driver->status, 'availability' => $availability->value, 'reason' => $reason];
            });

        return response()->json($drivers);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->mutate($request, null, 'created', [
            'route_id' => ['required', 'uuid'], 'driver_id' => ['required', 'uuid'], 'schedule_date' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function update(Request $request, string $assignment): RedirectResponse
    {
        return $this->mutate($request, $assignment, 'updated', [
            'driver_id' => ['required', 'uuid'], 'schedule_date' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function cancel(Request $request, string $assignment): RedirectResponse
    {
        return $this->mutate($request, $assignment, 'cancelled', ['confirmed' => ['required', 'accepted']]);
    }

    /** @param array<string, list<string>> $rules */
    private function mutate(Request $request, ?string $id, string $action, array $rules): RedirectResponse
    {
        if ($id !== null) {
            $rules['version'] = ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'];
        }
        $unsupported = array_diff_key($request->except('_token', '_method'), $rules);
        if ($unsupported !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($unsupported), 'This field is not accepted.'));
        }
        $data = $request->validate($rules);
        $changed = DB::transaction(function () use ($request, $id, $action, $data): bool {
            DB::select('select pg_advisory_xact_lock(?)', [81219001]);
            $actor = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->first();
            abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Supervisor
                && StaffOnboarding::ready($actor, 'completed') && EnforceActiveAccountSession::matchesSession($request, $actor), 403);

            $old = $id === null ? null : DB::table('iomdms.route_assignments')->where('assign_id', $id)->first();
            abort_if($id !== null && $old === null, 404);
            $route = $this->route($actor, $old->route_id ?? $data['route_id'], true);
            if ($route->status !== 'proposed') {
                $this->invalid('route_id', 'Approved and cancelled routes are read-only. Driver assignments cannot be changed.');
            }
            if ($action !== 'cancelled') {
                $this->assertRouteAndDate($route, $data['schedule_date'], true);
            }

            $drivers = array_unique(array_filter([$old?->delivery_staff_id, isset($data['driver_id']) ? strtolower($data['driver_id']) : null]));
            sort($drivers, SORT_STRING);
            foreach ($drivers as $driver) {
                DB::table('iomdms.delivery_staff')->where('user_id', $driver)->lock('FOR NO KEY UPDATE')->first();
            }
            foreach ($drivers as $driver) {
                DB::table('iomdms.system_users')->where('user_id', $driver)->lockForUpdate()->first();
                DB::table('iomdms.company_staff')->where('user_id', $driver)->lockForUpdate()->first();
            }
            $vehicles = DB::table('iomdms.vehicles')->where(function (Builder $q) use ($drivers, $old): void {
                $q->whereIn('owner_delivery_staff_id', $drivers);
                if ($old !== null) {
                    $q->orWhere('vehicle_id', $old->vehicle_id);
                }
            })->orderBy('vehicle_id')->lockForUpdate()->get()->keyBy('owner_delivery_staff_id');

            $current = $id === null ? null : DB::table('iomdms.route_assignments')->where('assign_id', $id)
                ->select('*')->selectRaw('xmin::text as version')->lockForUpdate()->first();
            if ($id !== null) {
                abort_if($current === null, 404);
                if ($current->version !== $data['version'] || $current->route_id !== $old->route_id
                    || $current->delivery_staff_id !== $old->delivery_staff_id || $current->vehicle_id !== $old->vehicle_id) {
                    $this->invalid('version', 'The journey changed. Reload the registry before retrying.');
                }
                if ($current->status !== 'scheduled') {
                    $this->invalid('journey', 'Only scheduled journeys can be changed.');
                }
            }

            $before = $current === null ? null : $this->snapshot($current, $route->zone_id);
            if ($action === 'cancelled') {
                $values = ['status' => 'cancelled'];
            } else {
                $driver = strtolower($data['driver_id']);
                if (! $this->driverRecords()->where('d.zone_id', $route->zone_id)->where('d.user_id', $driver)->exists()) {
                    $this->invalid('driver_id', 'Select an active, verified Driver with completed onboarding in the route zone.');
                }
                $vehicle = $vehicles->get($driver);
                if ($vehicle?->status !== 'available') {
                    $this->invalid('driver_id', 'The Driver must own an available vehicle.');
                }
                $availability = $this->availability->forDate($driver, $data['schedule_date']);
                if ($availability !== DriverAvailability::Available) {
                    $this->invalid('driver_id', 'Driver availability is '.$availability->value.' for this date.');
                }
                if ($this->conflicts($route->route_id, $driver, $vehicle->vehicle_id, $data['schedule_date'], $id)) {
                    $this->invalid('schedule_date', 'The route, Driver or vehicle has a scheduling conflict.');
                }
                $values = ['delivery_staff_id' => $driver, 'vehicle_id' => $vehicle->vehicle_id,
                    'schedule_date' => $data['schedule_date'], 'status' => 'scheduled'];
            }

            $after = [...($before ?? ['route_id' => $route->route_id, 'zone_id' => $route->zone_id]), ...$values];
            if ($before === $after) {
                return false;
            }
            if ($current !== null) {
                $this->assertNoDependencies($current);
            }
            $entity = $id ?? (string) Str::uuid();
            if ($id === null) {
                DB::table('iomdms.route_assignments')->insert(['assign_id' => $entity, 'route_id' => $route->route_id, ...$values]);
            } else {
                DB::table('iomdms.route_assignments')->where('assign_id', $entity)->update($values);
            }
            DB::table('iomdms.audit_logs')->insert([
                'actor_user_id' => $actor->getKey(), 'entity_type' => 'route_assignments', 'entity_id' => $entity,
                'action' => 'journey.'.$action, 'old_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
            ]);

            return true;
        }, 3);
        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Journey '.$action.'.' : 'No journey changes.']);

        return back();
    }

    private function assignments(User $actor): Builder
    {
        $today = AssignmentPeriod::today();

        return AssignmentPeriod::query($today, $today)->where('supervisor_id', $actor->getKey());
    }

    private function zones(User $actor): Builder
    {
        return DB::table('iomdms.zones')->when($actor->supportedRole() === UserRole::Supervisor,
            fn (Builder $q) => $q->whereIn('zone_id', $this->assignments($actor)->select('zone_id')));
    }

    private function route(User $actor, string $id, bool $lock): stdClass
    {
        $zone = DB::table('iomdms.routes')->where('route_id', $id)->value('zone_id');
        abort_unless(is_string($zone), 404);
        $scope = $this->assignments($actor)->where('zone_id', $zone)->orderBy('assignment_id');
        abort_if(($lock ? $scope->lockForUpdate() : $scope)->first(['assignment_id']) === null, 404);
        $route = DB::table('iomdms.routes as r')->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->where('r.route_id', $id)->where('r.zone_id', $zone)->select('r.route_id', 'r.zone_id', 'r.status', 'z.delivery_day')
            ->when($lock, fn (Builder $q) => $q->lock('FOR UPDATE OF r FOR SHARE OF z'))->first();
        abort_if($route === null, 404);

        return $route;
    }

    private function assertRouteAndDate(stdClass $route, string $date, bool $lock): void
    {
        if ($route->status !== 'proposed' || ! $this->ready($route->route_id, $lock)) {
            $this->invalid('route_id', 'Select an eligible route with a fully located and ordered stop list. Approved routes are read-only.');
        }
        if ($date < now()->toDateString() || Carbon::parse($date)->dayOfWeekIso !== (int) $route->delivery_day) {
            $this->invalid('schedule_date', 'Use today or a future date matching the zone delivery day.');
        }
    }

    private function ready(string $route, bool $lock): bool
    {
        $stops = DB::table('iomdms.route_stops')->where('route_id', $route)->orderBy('stop_sequence')->get(['outside_worker_id', 'stop_sequence']);
        if ($stops->isEmpty() || $stops->pluck('stop_sequence')->all() !== range(1, $stops->count())) {
            return false;
        }
        $ids = $stops->pluck('outside_worker_id');
        if ($lock) {
            DB::table('iomdms.outside_workers')->whereIn('user_id', $ids)->orderBy('user_id')->lock('FOR NO KEY UPDATE')->get(['user_id']);
        }

        $eligible = DB::table('iomdms.outside_workers as w')->join('iomdms.company_staff as s', 's.user_id', '=', 'w.user_id')
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'w.user_id')
            ->whereIn('w.user_id', $ids)->where('w.zone_id', DB::table('iomdms.routes')->where('route_id', $route)->select('zone_id'))
            ->whereRaw(StaffOnboarding::completedStatusSql('s', 'u'))->where('u.account_status', 'active')->where('u.role', UserRole::Worker->value)
            ->whereNotNull('u.email_verified_at')->whereNotNull('u.password_set_at')
            ->whereNotNull('w.latitude')->whereNotNull('w.longitude')->orderBy('w.user_id')
            ->when($lock, fn (Builder $q) => $q->lock('FOR SHARE OF s, u'))->pluck('w.user_id')->all();

        return count($eligible) === $stops->count();
    }

    private function driverRecords(): Builder
    {
        return DB::table('iomdms.delivery_staff as d')->join('iomdms.system_users as u', 'u.user_id', '=', 'd.user_id')
            ->join('iomdms.company_staff as s', 's.user_id', '=', 'd.user_id')
            ->where('u.role', UserRole::Driver->value)->where('u.account_status', 'active')->whereNotNull('u.email_verified_at')
            ->whereNotNull('u.password_set_at')->whereRaw(StaffOnboarding::completedStatusSql('s', 'u'));
    }

    private function conflicts(string $route, string $driver, string $vehicle, string $date, ?string $exclude): bool
    {
        return DB::table('iomdms.route_assignments')->where('status', '<>', 'cancelled')
            ->when($exclude !== null, fn (Builder $q) => $q->where('assign_id', '<>', $exclude))
            ->where(function (Builder $q) use ($route, $driver, $vehicle, $date): void {
                $q->where(fn (Builder $sameDay) => $sameDay->where('schedule_date', $date)
                    ->where(fn (Builder $match) => $match->where('route_id', $route)->orWhere('delivery_staff_id', $driver)->orWhere('vehicle_id', $vehicle)))
                    ->orWhere(fn (Builder $active) => $active->where('status', 'in_progress')
                        ->where(fn (Builder $match) => $match->where('delivery_staff_id', $driver)->orWhere('vehicle_id', $vehicle)));
            })->exists();
    }

    private function assertNoDependencies(stdClass $journey): void
    {
        foreach (self::PROTECTED_FIELDS as $field) {
            if ($journey->$field !== null) {
                $this->invalid('journey', 'This journey has protected execution, agreement or distance data.');
            }
        }
        foreach (['route_stop_visits', 'location_updates', 'stock_handovers', 'driver_earnings'] as $table) {
            if (DB::table('iomdms.'.$table)->where('route_assignment_id', $journey->assign_id)->exists()) {
                $this->invalid('journey', 'This journey has linked operational records and cannot be changed.');
            }
        }
    }

    /** @return array<string, string> */
    private function snapshot(stdClass $journey, string $zone): array
    {
        return ['route_id' => $journey->route_id, 'zone_id' => $zone, 'delivery_staff_id' => $journey->delivery_staff_id,
            'vehicle_id' => $journey->vehicle_id, 'schedule_date' => $journey->schedule_date, 'status' => $journey->status];
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
