<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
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
            'status' => ['nullable', Rule::in(['proposed', 'approved', 'rejected'])],
        ]);
        $filters = ['search' => '', 'zone_id' => '', 'status' => '', ...array_filter($filters, fn ($value): bool => $value !== null)];
        $scope = $supervisor ? $this->assignments($actor)->select('zone_id') : null;
        $routes = DB::table('iomdms.routes as r')
            ->join('iomdms.zones as z', 'z.zone_id', '=', 'r.zone_id')
            ->select('r.route_id', 'r.route_name', 'r.zone_id', 'z.zone_name', 'r.status')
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

    /**
     * @param  array<string, list<string>>  $fields
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $fields): array
    {
        $rules = ['route_name' => ['required', 'string', 'max:180'], ...$fields];
        $unsupported = array_diff_key($request->except('_method', '_token'), $rules);
        if ($unsupported !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_keys($unsupported), 'This field is not accepted for this action.'));
        }

        return $request->validate($rules);
    }

    private function assignments(User $actor): Builder
    {
        $today = now()->toDateString();

        return DB::table('iomdms.supervisor_zone_assignments')
            ->where('supervisor_id', $actor->getKey())->where('status', 'active')
            ->where('effective_from', '<=', $today)
            ->where(fn (Builder $query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today));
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
                && $actor->hasVerifiedEmail() && EnforceActiveAccountSession::matchesSession($request, $actor), 403);

            return $mutation($actor);
        }, 3);
    }

    /**
     * @param  array<string, string>|null  $before
     * @param  array<string, string>  $after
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
