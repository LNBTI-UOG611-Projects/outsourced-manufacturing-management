<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class VehicleRegistryController extends Controller
{
    private const STATUSES = ['available', 'unavailable'];

    public function index(Request $request): Response
    {
        $role = $request->user()->supportedRole();
        $page = match ($role) {
            UserRole::Admin => 'admin/vehicles',
            UserRole::Manager => 'manager/vehicles',
            UserRole::Supervisor => 'supervisor/vehicles',
            default => abort(403),
        };
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:160'], 'status' => ['nullable', Rule::in(self::STATUSES)]]);
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';
        $vehicles = DB::table('iomdms.vehicles as v')
            ->join('iomdms.system_users as u', 'u.user_id', '=', 'v.owner_delivery_staff_id')
            ->select('v.vehicle_id', 'v.number', 'v.status', 'u.name as driver_name')
            ->selectRaw('v.xmin::text as version')
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.addcslashes($search, '\\%_').'%';
                $query->where(fn ($match) => $match->where('v.number', 'ilike', $needle)->orWhere('u.name', 'ilike', $needle));
            })
            ->when($status !== '', fn ($query) => $query->where('v.status', $status))
            ->orderBy('v.number')->orderBy('v.vehicle_id')->paginate(15)->withQueryString();

        if ($role === UserRole::Supervisor) {
            $assignments = $this->activeAssignments(array_values($vehicles->getCollection()->map(fn (stdClass $vehicle): string => $vehicle->vehicle_id)->all()));
            $vehicles->through(function (stdClass $vehicle) use ($assignments): stdClass {
                $vehicle->assignment_impact = $this->assignmentImpact($assignments[$vehicle->vehicle_id] ?? []);

                return $vehicle;
            });
        }

        return Inertia::render($page, [
            'vehicles' => $vehicles,
            'filters' => compact('search', 'status'),
            'drivers' => $role === UserRole::Admin ? DB::table('iomdms.delivery_staff as d')
                ->join('iomdms.company_staff as s', 's.user_id', '=', 'd.user_id')
                ->join('iomdms.system_users as u', 'u.user_id', '=', 'd.user_id')
                ->leftJoin('iomdms.vehicles as v', 'v.owner_delivery_staff_id', '=', 'd.user_id')
                ->whereNull('v.vehicle_id')->where('u.account_status', 'active')
                ->where('u.role', UserRole::Driver->value)->whereNotNull('u.email_verified_at')
                ->where('s.status', 'active')->orderBy('u.name')->orderBy('d.user_id')
                ->get(['d.user_id', 'u.name']) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateVehicle($request, [
            'driver' => ['required', 'uuid'],
            'owner_delivery_staff_id' => ['missing'],
            'status' => ['missing'],
        ]);
        $this->write($request, UserRole::Admin, function (User $actor) use ($data): void {
            $driver = $this->lockDriver($data['driver']);
            if ($driver->supportedRole() !== UserRole::Driver || $driver->account_status !== 'active' || ! $driver->hasVerifiedEmail()
                || DB::table('iomdms.company_staff')->where('user_id', $driver->getKey())->value('status') !== 'active') {
                throw ValidationException::withMessages(['driver' => 'Select an active, verified Driver with an active staff profile.']);
            }
            if (DB::table('iomdms.vehicles')->where('owner_delivery_staff_id', $driver->getKey())->exists()) {
                throw ValidationException::withMessages(['driver' => 'This Driver already owns a vehicle.']);
            }
            $this->ensureNumberAvailable($data['number']);
            $id = (string) Str::uuid();
            $values = ['number' => $data['number'], 'status' => 'available', 'owner_delivery_staff_id' => $driver->getKey()];
            DB::table('iomdms.vehicles')->insert(['vehicle_id' => $id, ...$values]);
            $this->audit($actor, $id, 'vehicle.registered', null, $values);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Vehicle registered.']);

        return back();
    }

    public function update(Request $request, string $vehicle): RedirectResponse
    {
        $data = $this->validateVehicle($request, [
            'version' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            'driver' => ['missing'], 'owner_delivery_staff_id' => ['missing'], 'status' => ['missing'],
        ]);

        return $this->updateVehicle($request, $vehicle, UserRole::Admin, $data);
    }

    public function updateAvailability(Request $request, string $vehicle): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:/^[0-9]+$/D', 'max:10'],
            'status' => ['required', Rule::in(self::STATUSES)],
            'confirmed' => ['required', 'accepted'],
            'assignment_token' => ['required_if:status,unavailable', 'nullable', 'string', 'size:64'],
            'number' => ['missing'], 'driver' => ['missing'], 'owner_delivery_staff_id' => ['missing'],
        ]);

        return $this->updateVehicle($request, $vehicle, UserRole::Supervisor, $data);
    }

    /** @param array<string, mixed> $data */
    private function updateVehicle(Request $request, string $vehicle, UserRole $role, array $data): RedirectResponse
    {
        $changed = false;
        $this->write($request, $role, function (User $actor) use ($vehicle, $role, $data, &$changed): void {
            $owner = DB::table('iomdms.vehicles')->where('vehicle_id', $vehicle)->value('owner_delivery_staff_id');
            abort_unless(is_string($owner), 404);
            $this->lockDriver($owner);
            $current = DB::table('iomdms.vehicles')->select('*')->selectRaw('xmin::text as version')
                ->where('vehicle_id', $vehicle)->lockForUpdate()->firstOrFail();
            if ($current->version !== $data['version'] || $current->owner_delivery_staff_id !== $owner) {
                throw ValidationException::withMessages(['version' => 'The vehicle changed. Close this dialog and reopen it before saving.']);
            }
            if ($role === UserRole::Admin) {
                $this->ensureNumberAvailable($data['number'], $vehicle);
                $changes = ['number' => $data['number']];
            } else {
                if ($current->status === 'available' && $data['status'] === 'unavailable') {
                    $impact = $this->assignmentImpact($this->activeAssignments([$vehicle])[$vehicle] ?? []);
                    if ($impact['token'] !== $data['assignment_token']) {
                        throw ValidationException::withMessages(['assignment_token' => 'Affected assignments changed. Reload the registry and review the warning before confirming again.']);
                    }
                }
                $changes = ['status' => $data['status']];
            }
            $before = $this->snapshot($current);
            $after = [...$before, ...$changes];
            if ($before !== $after) {
                DB::table('iomdms.vehicles')->where('vehicle_id', $vehicle)->update($changes);
                $this->audit($actor, $vehicle, 'vehicle.updated', $before, $after);
                $changed = true;
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed ? 'Vehicle updated.' : 'No vehicle changes.']);

        return back();
    }

    /**
     * @param  list<string>  $vehicles
     * @return array<string, list<string>>
     */
    private function activeAssignments(array $vehicles): array
    {
        $assignments = [];
        foreach (DB::table('iomdms.route_assignments')->whereIn('vehicle_id', $vehicles)
            ->whereIn('status', ['scheduled', 'in_progress'])->orderBy('assign_id')
            ->get(['vehicle_id', 'assign_id', 'status']) as $row) {
            $assignments[$row->vehicle_id][] = $row->status.':'.$row->assign_id;
        }

        return $assignments;
    }

    /**
     * @param  list<string>  $assignments
     * @return array{scheduled: int, in_progress: int, token: string}
     */
    private function assignmentImpact(array $assignments): array
    {
        return [
            'scheduled' => count(array_filter($assignments, fn (string $assignment): bool => str_starts_with($assignment, 'scheduled:'))),
            'in_progress' => count(array_filter($assignments, fn (string $assignment): bool => str_starts_with($assignment, 'in_progress:'))),
            'token' => hash('sha256', implode(',', $assignments)),
        ];
    }

    /**
     * @param  array<string, list<mixed>>  $extra
     * @return array<string, mixed>
     */
    private function validateVehicle(Request $request, array $extra): array
    {
        $number = $request->input('number');
        if (is_string($number)) {
            $request->merge(['number' => Str::upper(trim($number))]);
        }

        return $request->validate(['number' => ['required', 'string', 'max:40'], ...$extra]);
    }

    private function write(Request $request, UserRole $role, Closure $mutation): void
    {
        try {
            DB::transaction(function () use ($request, $role, $mutation): void {
                // Share the account lifecycle gate before taking actor and Driver identity locks.
                DB::select('select pg_advisory_xact_lock(?)', [81219001]);
                $actor = User::query()->whereKey($request->user()->getKey())->lockForUpdate()->first();
                abort_unless($actor instanceof User && $actor->supportedRole() === $role
                    && $actor->hasVerifiedEmail() && EnforceActiveAccountSession::matchesSession($request, $actor), 403);
                $mutation($actor);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $constraint = $exception->errorInfo[2] ?? '';
            foreach (['vehicles_number_key' => 'number', 'vehicles_owner_delivery_staff_id_key' => 'driver'] as $name => $field) {
                if (str_contains($constraint, '"'.$name.'"')) {
                    throw ValidationException::withMessages([$field => $field === 'number' ? 'This registration number is already in use.' : 'This Driver already owns a vehicle.']);
                }
            }
            throw $exception;
        }
    }

    private function lockDriver(string $id): User
    {
        $driver = DB::table('iomdms.delivery_staff')->where('user_id', $id)->lock('FOR NO KEY UPDATE')->first();
        if ($driver === null) {
            throw ValidationException::withMessages(['driver' => 'The selected Driver has no eligible staff profile.']);
        }

        $user = User::query()->whereKey($id)->lockForUpdate()->first();
        if ($user === null
            || DB::table('iomdms.company_staff')->where('user_id', $id)->lockForUpdate()->first() === null) {
            throw ValidationException::withMessages(['driver' => 'The selected Driver has no eligible staff profile.']);
        }

        return $user;
    }

    private function ensureNumberAvailable(string $number, ?string $except = null): void
    {
        if (DB::table('iomdms.vehicles')->whereRaw('upper(number) = upper(?)', [$number])
            ->when($except !== null, fn ($query) => $query->where('vehicle_id', '<>', $except))->exists()) {
            throw ValidationException::withMessages(['number' => 'This registration number is already in use.']);
        }
    }

    /** @return array<string, string> */
    private function snapshot(stdClass $row): array
    {
        return ['number' => $row->number, 'status' => $row->status, 'owner_delivery_staff_id' => $row->owner_delivery_staff_id];
    }

    /** @param array<string, string>|null $before
     * @param  array<string, string>  $after
     */
    private function audit(User $actor, string $id, string $action, ?array $before, array $after): void
    {
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor->getKey(), 'action' => $action, 'entity_type' => 'vehicles', 'entity_id' => $id,
            'old_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($after, JSON_THROW_ON_ERROR),
        ]);
    }
}
