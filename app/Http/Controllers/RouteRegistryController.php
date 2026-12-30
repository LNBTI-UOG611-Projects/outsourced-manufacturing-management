<?php

namespace App\Http\Controllers;

use App\Actions\StaffOnboarding;
use App\Distribution\RoutePlanInput;
use App\Distribution\SupervisorRoutePlanning;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RouteRegistryController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $supervisor = $actor->supportedRole() === UserRole::Supervisor;
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:180'],
            'zone_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(['proposed', 'approved', 'cancelled'])],
        ]);
        $filters = ['search' => '', 'zone_id' => '', 'status' => '', ...array_filter($filters, fn ($value): bool => $value !== null)];
        $scope = $supervisor ? $this->assignments($actor)->select('zone_id') : null;
        $routes = DB::table('iomdms.routes as r')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->select('r.route_id', 'r.route_name', 'r.zone_id', 'z.zone_name', 'r.status')
            ->selectRaw('exists (select 1 from iomdms.route_assignments a where a.route_id = r.route_id) as has_journey')
            ->when($supervisor, fn (Builder $query) => $query->selectRaw('r.xmin::text as version'))
            ->when($scope !== null, fn (Builder $query) => $query->whereIn('r.zone_id', $scope))
            ->when($filters['zone_id'] !== '', fn (Builder $query) => $query->where('r.zone_id', $filters['zone_id']))
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('r.status', $filters['status']))
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $needle = '%'.addcslashes($filters['search'], '\%_').'%';
                $query->where(fn (Builder $match) => $match->where('r.route_name', 'ilike', $needle)->orWhere('z.zone_name', 'ilike', $needle));
            })
            ->orderBy('z.zone_name')->orderBy('r.route_name')->orderBy('r.route_id')
            ->paginate(15)->withQueryString();

        // Keep unauthorized filter values out of page props.
        $zones = DB::table('iomdms.zones')->when($scope !== null, fn (Builder $query) => $query->whereIn('zone_id', $scope))
            ->orderBy('zone_name')->orderBy('zone_id')->get(['zone_id', 'zone_name']);
        if (! $zones->contains('zone_id', strtolower($filters['zone_id']))) {
            $filters['zone_id'] = '';
        } else {
            $filters['zone_id'] = strtolower($filters['zone_id']);
        }

        return Inertia::render($supervisor ? 'supervisor/routes' : 'manager/routes', compact('routes', 'zones', 'filters'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, ['zone_id' => ['required', 'uuid']]);
        $this->write($request, function (User $actor) use ($data): void {
            if (! $this->lockAssignment($actor, $data['zone_id'])) {
                throw ValidationException::withMessages(['zone_id' => 'Select a zone currently assigned to you.']);
            }

            $id = (string) Str::uuid();
            $values = ['zone_id' => strtolower($data['zone_id']), 'route_name' => $data['route_name'], 'status' => 'proposed'];
            DB::table('iomdms.routes')->insert(['route_id' => $id, ...$values]);
            $this->audit($actor, $id, 'route.created', null, $values);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Route created.']);

        return back();
    }

    public function update(Request $request, string $route): RedirectResponse
    {
        $data = $this->validated($request, ['version' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10']]);
        $changed = $this->write($request, function (User $actor) use ($route, $data): bool {
            $zone = DB::table('iomdms.routes')->where('route_id', $route)->value('zone_id');
            abort_unless(is_string($zone) && $this->lockAssignment($actor, $zone), 404);
            $current = DB::table('iomdms.routes')->where('route_id', $route)->where('zone_id', $zone)
                ->select('zone_id', 'route_name', 'status')->selectRaw('xmin::text as version')
                ->lockForUpdate()->first();
            abort_if($current === null, 404);

            if ($current->status !== 'proposed') {
                throw ValidationException::withMessages(['route_name' => 'Only proposed routes can be renamed.']);
            }
            if ($current->version !== $data['version']) {
                throw ValidationException::withMessages(['version' => 'This route changed. Close this dialog and reopen it before saving.']);
            }
            app(SupervisorRoutePlanning::class)->assertStructuralEdit($route);
            if ($current->route_name === $data['route_name']) {
                return false;
            }

            $previous = ['zone_id' => $zone, 'status' => $current->status, 'route_name' => $current->route_name];
            DB::table('iomdms.routes')->where('route_id', $route)->update(['route_name' => $data['route_name']]);
            $this->audit($actor, $route, 'route.renamed', $previous, [...$previous, 'route_name' => $data['route_name']]);

            return true;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Route renamed.' : 'No route changes.']);

        return back();
    }

    public function stops(Request $request, string $route): Response
    {
        $actor = $request->user();
        $supervisor = $actor->supportedRole() === UserRole::Supervisor;
        $current = DB::table('iomdms.routes as r')->join('iomdms.zones as z', 'r.zone_id', '=', 'z.zone_id')
            ->where('r.route_id', $route)
            ->when($supervisor, fn (Builder $query) => $query->whereIn('r.zone_id', $this->assignments($actor)->select('zone_id')))
            ->select('r.route_id', 'r.route_name', 'r.zone_id', 'r.status', 'z.zone_name')
            ->selectRaw('r.xmin::text as version')->first();
        abort_if($current === null, 404);

        $reason = match (true) {
            ! $supervisor => 'Manager access is read-only.',
            $current->status !== 'proposed' => 'Only proposed routes can be edited.',
            $this->hasJourney($route) => $this->structuralEditReason($route),
            default => null,
        };
        $stops = $this->workerRecords()->join('iomdms.route_stops as stop', 'stop.outside_worker_id', '=', 'w.user_id')
            ->where('stop.route_id', $route)->orderBy('stop.stop_sequence')->orderBy('stop.stop_id')
            ->select('w.user_id', 'u.name', 'w.address', 'w.latitude', 'w.longitude', 'stop.stop_sequence')
            ->selectRaw("(w.zone_id = ? and u.role = ? and u.account_status = 'active'
                and u.email_verified_at is not null and u.password_set_at is not null
                and ".StaffOnboarding::completedStatusSql('s', 'u').') as eligible', [$current->zone_id, UserRole::Worker->value])
            ->get();
        $workers = $reason === null ? $this->eligibleWorkers($current->zone_id)
            ->whereNotIn('w.user_id', $stops->pluck('user_id'))
            ->orderBy('u.name')->orderBy('w.user_id')->get(['w.user_id', 'u.name', 'w.address', 'w.latitude', 'w.longitude']) : [];

        return Inertia::render($supervisor ? 'supervisor/route-stops' : 'manager/route-stops', [
            'route' => $current, 'stops' => $stops, 'workers' => $workers, 'readOnlyReason' => $reason,
        ]);
    }

    public function updateStops(Request $request, string $route): RedirectResponse
    {
        $input = $request->input('workers');
        if (is_array($input)) {
            $request->merge(['workers' => array_map(fn ($id) => is_string($id) ? strtolower($id) : $id, $input)]);
        }
        $data = $this->validateFields($request, [
            'workers' => ['present', 'array', 'list'],
            'workers.*' => ['required', 'uuid', 'distinct:strict'],
            'version' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
        ]);

        $changed = $this->write($request, function (User $actor) use ($route, $data, $request): bool {
            $zone = DB::table('iomdms.routes')->where('route_id', $route)->value('zone_id');
            abort_unless(is_string($zone) && $this->lockAssignment($actor, $zone), 404);
            $current = DB::table('iomdms.routes')->where('route_id', $route)->where('zone_id', $zone)
                ->select('status', 'generated_at', 'optimization_status', 'estimated_duration_min')
                ->selectRaw('xmin::text as version')->lockForUpdate()->first();
            abort_if($current === null, 404);
            if ($current->status !== 'proposed') {
                throw ValidationException::withMessages(['workers' => 'Only proposed routes can be edited.']);
            }
            if ($current->version !== $data['version']) {
                throw ValidationException::withMessages(['version' => 'This route changed. Reload the stop list before saving again.']);
            }
            if ($this->hasJourney($route)) {
                try {
                    app(SupervisorRoutePlanning::class)->assertStructuralEdit($route);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['workers' => collect($exception->errors())->flatten()->all()]);
                }
                $assignment = DB::table('iomdms.route_assignments')->where('route_id', $route)->select('*')->selectRaw('xmin::text as version')->firstOrFail();
                $name = DB::table('iomdms.routes')->where('route_id', $route)->value('route_name');
                $copy = RoutePlanInput::withPayload($request, [
                    'route_name' => $name, 'name_automatic' => false, 'driver_id' => $assignment->delivery_staff_id,
                    'schedule_date' => $assignment->schedule_date, 'worker_ids' => $data['workers'],
                    'expected' => ['route' => $current->version, 'assignment' => $assignment->version],
                ]);
                try {
                    app(SupervisorRoutePlanning::class)->update($copy, $assignment->assign_id);
                } catch (ValidationException $exception) {
                    $errors = [];
                    foreach ($exception->errors() as $field => $messages) {
                        $key = str_starts_with($field, 'worker_ids') ? str_replace('worker_ids', 'workers', $field) : ($field === 'expected' ? 'version' : 'workers');
                        $errors[$key] = [...($errors[$key] ?? []), ...$messages];
                    }
                    throw ValidationException::withMessages($errors);
                }

                return true;
            }
            $query = DB::table('iomdms.route_stops')->where('route_id', $route);
            $before = (clone $query)->orderBy('stop_sequence')->orderBy('stop_id')
                ->get(['stop_id', 'outside_worker_id', 'stop_sequence']);
            if ($before->pluck('outside_worker_id')->all() === $data['workers']) {
                return false;
            }
            $existing = $before->keyBy('outside_worker_id');
            $additions = array_diff($data['workers'], $existing->keys()->all());
            sort($additions, SORT_STRING);
            foreach ($additions as $worker) {
                $subtype = DB::table('iomdms.outside_workers')->where('user_id', $worker)
                    ->lock('FOR NO KEY UPDATE')->first(['zone_id']);
                if ($subtype?->zone_id !== $zone || $this->eligibleWorkers($zone)->where('w.user_id', $worker)
                    ->lock('FOR SHARE OF s, u')->first(['w.user_id']) === null) {
                    throw ValidationException::withMessages(['workers' => 'New stops require an active Outside Worker in this zone. Reload the available workers and try again.']);
                }
            }
            (clone $query)->whereNotIn('outside_worker_id', $data['workers'])->delete();
            (clone $query)->update(['stop_sequence' => null]);
            $after = [];
            foreach ($data['workers'] as $index => $worker) {
                $id = $existing->get($worker)?->stop_id;
                if ($id === null) {
                    $id = (string) Str::uuid();
                    DB::table('iomdms.route_stops')->insert([
                        'route_id' => $route, 'stop_id' => $id, 'outside_worker_id' => $worker, 'stop_sequence' => $index + 1,
                    ]);
                } else {
                    (clone $query)->where('stop_id', $id)->update(['stop_sequence' => $index + 1]);
                }
                $after[] = ['stop_id' => $id, 'outside_worker_id' => $worker, 'stop_sequence' => $index + 1];
            }
            $metadata = ['generated_at' => null, 'optimization_status' => 'not_optimized', 'estimated_duration_min' => null];
            DB::table('iomdms.routes')->where('route_id', $route)->update($metadata);
            $this->audit($actor, $route, 'route.stops_updated', [
                'zone_id' => $zone, 'stops' => $before->all(), 'optimization' => array_intersect_key((array) $current, $metadata),
            ], ['zone_id' => $zone, 'stops' => $after, 'optimization' => $metadata]);

            return true;
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Stops saved.' : 'No stop changes.']);

        return back();
    }

    private function hasJourney(string $route): bool
    {
        return DB::table('iomdms.route_assignments')->where('route_id', $route)->exists();
    }

    private function structuralEditReason(string $route): ?string
    {
        try {
            app(SupervisorRoutePlanning::class)->assertStructuralEdit($route, lock: false);

            return null;
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first() ?? 'This route has protected history.';
        }
    }

    private function workerRecords(): Builder
    {
        return DB::table('iomdms.outside_workers as w')
            ->join('iomdms.company_staff as s', 's.user_id', '=', 'w.user_id')
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'w.user_id');
    }

    private function eligibleWorkers(string $zone): Builder
    {
        return $this->workerRecords()->where('w.zone_id', $zone)->where('u.role', UserRole::Worker->value)
            ->where('u.account_status', 'active')->whereNotNull('u.email_verified_at')
            ->whereNotNull('u.password_set_at')->whereRaw(StaffOnboarding::completedStatusSql('s', 'u'));
    }

    /**
     * @param  array<string, list<string>>  $fields
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $fields): array
    {
        return $this->validateFields($request, ['route_name' => ['required', 'string', 'max:180'], ...$fields]);
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @return array<string, mixed>
     */
    private function validateFields(Request $request, array $rules): array
    {
        $unsupported = array_diff_key($request->except('_method', '_token'), $rules);
        if ($unsupported !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($unsupported), 'This field is not accepted for this action.'));
        }

        return $request->validate($rules);
    }

    private function assignments(User $actor): Builder
    {
        $today = AssignmentPeriod::today();

        return AssignmentPeriod::query($today, $today)->where('supervisor_id', $actor->getKey());
    }

    private function lockAssignment(User $actor, string $zone): bool
    {
        return $this->assignments($actor)->where('zone_id', $zone)->orderBy('assignment_id')
            ->lockForUpdate()->first(['assignment_id']) !== null;
    }

    /**
     * @template T
     *
     * @param  Closure(User): T  $mutation
     * @return T
     */
    private function write(Request $request, Closure $mutation): mixed
    {
        return DB::transaction(function () use ($request, $mutation) {
            DB::select('select pg_advisory_xact_lock(?)', [81219001]);
            $actor = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->first();
            abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Supervisor
                && StaffOnboarding::ready($actor, 'completed') && EnforceActiveAccountSession::matchesSession($request, $actor), 403);

            return $mutation($actor);
        }, 3);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(User $actor, string $route, string $action, ?array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor->getKey(), 'entity_id' => $route,
            'entity_type' => 'routes', 'action' => $action,
            'old_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }
}
