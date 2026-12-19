<?php

namespace App\Http\Controllers\Admin;

use App\Actions\LockAdministratorForAccountWrite;
use App\Actions\StaffOnboarding;
use App\Actions\WriteStaffProfile;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\UserRole;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AccountController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeAdministrator($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:160'],
            'role' => ['nullable', Rule::in(array_column(UserRole::cases(), 'value'))],
            'status' => ['nullable', Rule::in(['active', 'deactivated', 'verified', 'not_verified'])],
            'zone_id' => ['nullable', 'uuid', Rule::exists(DB::getDefaultConnection().'.iomdms.zones', 'zone_id')],
        ]);
        if (! in_array($filters['role'] ?? '', ['supervisor', 'delivery_staff', 'outside_worker'], true)) {
            $filters['zone_id'] = '';
        }

        $query = User::query()
            ->leftJoin('iomdms.company_staff as staff', 'staff.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.managers as manager_profile', 'manager_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.supervisors as supervisor_profile', 'supervisor_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.delivery_staff as driver_profile', 'driver_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.outside_workers as worker_profile', 'worker_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.zones as worker_zone', 'worker_zone.zone_id', '=', 'worker_profile.zone_id')
            ->leftJoin('iomdms.zones as driver_zone', 'driver_zone.zone_id', '=', 'driver_profile.zone_id')
            ->leftJoin('iomdms.vehicles as vehicle', 'vehicle.owner_delivery_staff_id', '=', 'system_users.user_id')
            ->selectRaw('coalesce(worker_profile.zone_id, driver_profile.zone_id) as zone_id')
            ->addSelect([
                'system_users.user_id', 'system_users.name', 'system_users.email', 'system_users.role',
                'system_users.account_status', 'system_users.email_verified_at', 'system_users.profile_pic',
                'staff.employee_code', 'staff.contact_no', 'staff.nic', 'staff.description', 'staff.onboarding_status',
                'worker_profile.address', 'worker_profile.latitude', 'worker_profile.longitude', 'system_users.password_set_at',
                'driver_profile.licence_no', 'worker_zone.zone_name as worker_zone_name', 'driver_zone.zone_name as driver_zone_name',
                'vehicle.number as vehicle_number', 'vehicle.status as vehicle_status',
            ])
            ->selectRaw('(system_users.two_factor_secret IS NOT NULL AND system_users.two_factor_confirmed_at IS NOT NULL) AS two_factor_enabled')
            ->selectRaw("CASE
                WHEN system_users.role = 'admin' THEN 'not_required'
                WHEN staff.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'manager' AND manager_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'supervisor' AND supervisor_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'delivery_staff' AND driver_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'outside_worker' AND worker_profile.user_id IS NULL THEN 'incomplete'
                WHEN staff.onboarding_status = 'completed' THEN 'complete'
                ELSE 'pending' END AS profile_state");
        if (filled($filters['search'] ?? null)) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search']));
            $query->where(fn ($accounts) => $accounts
                ->where('system_users.name', 'ilike', '%'.$escaped.'%')
                ->orWhere('system_users.email', 'ilike', '%'.$escaped.'%'));
        }
        if (filled($filters['role'] ?? null)) {
            $query->where('system_users.role', $filters['role']);
        }
        if (filled($filters['zone_id'] ?? null)) {
            if ($filters['role'] === 'supervisor') {
                $today = now()->toDateString();
                $query->whereExists(fn ($assignments) => $assignments->selectRaw('1')
                    ->from('iomdms.supervisor_zone_assignments as zone_assignment')
                    ->whereColumn('zone_assignment.supervisor_id', 'system_users.user_id')
                    ->where('zone_assignment.zone_id', $filters['zone_id'])
                    ->where('zone_assignment.status', 'active')
                    ->where('zone_assignment.effective_from', '<=', $today)
                    ->where(fn ($dates) => $dates->whereNull('zone_assignment.effective_to')
                        ->orWhere('zone_assignment.effective_to', '>=', $today)));
            } else {
                $query->where($filters['role'] === 'delivery_staff' ? 'driver_profile.zone_id' : 'worker_profile.zone_id', $filters['zone_id']);
            }
        }
        if (in_array($filters['status'] ?? '', ['active', 'deactivated'], true)) {
            $query->where('system_users.account_status', $filters['status']);
        }
        if (in_array($filters['status'] ?? '', ['verified', 'not_verified'], true)) {
            $verified = $filters['status'] === 'verified';
            $ids = (clone $query)->get()->filter(fn (User $account): bool => $this->verificationComplete($account) === $verified)
                ->pluck('user_id');
            $query->whereIn('system_users.user_id', $ids);
        }

        $accounts = $query->orderBy('system_users.name')->orderBy('system_users.user_id')->paginate(15)->withQueryString();
        $accounts->through(function (User $account): array {
            $hasPhoto = StaffOnboarding::hasPhoto($account);

            return [
                ...$account->toArray(),
                'profile_pic' => $hasPhoto ? route('admin.accounts.photo', $account->user_id, absolute: false)
                    .'?v='.hash('sha256', (string) $account->profile_pic) : null,
                'has_profile_photo' => $hasPhoto,
                'setup_resend_available_at' => (int) $this->resendCache()->get($this->resendKey($account), 0),
            ];
        });

        return Inertia::render('admin/user-accounts', [
            'accounts' => $accounts,
            'filters' => [
                'search' => $filters['search'] ?? '',
                'role' => $filters['role'] ?? '',
                'status' => $filters['status'] ?? '',
                'zone_id' => $filters['zone_id'] ?? '',
            ],
            'roles' => array_map(fn (UserRole $role): array => [
                'value' => $role->value,
                'employee_code_preview' => $role === UserRole::Admin ? null : WriteStaffProfile::employeeCodePreview($role),
                'label' => match ($role) {
                    UserRole::Driver => 'Delivery Staff',
                    UserRole::Worker => 'Outside Worker',
                    default => $role->name,
                },
            ], UserRole::cases()),
            'zones' => DB::table('iomdms.zones')->orderBy('zone_name')->get(['zone_id', 'zone_name']),
            'notice' => $request->session()->get('account_notice'),
        ]);
    }

    private function verificationComplete(User $account): bool
    {
        return StaffOnboarding::verified($account);
    }

    public function photo(Request $request, User $account): StreamedResponse
    {
        $this->authorizeAdministrator($request);
        $path = StaffOnboarding::photoPath($account);
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->authorizeAdministrator($request);
        $role = $request->input('role');
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'role' => ['required', Rule::in(['manager', 'supervisor', 'outside_worker', 'delivery_staff'])],
            'confirmed' => ['accepted'],
            ...WriteStaffProfile::rules($request, is_string($role) ? UserRole::tryFrom($role) : null),
        ]);
        $email = trim($validated['email']);
        $this->ensureUniqueEmail($email);

        try {
            $account = DB::transaction(function () use ($request, $actor, $validated, $email): User {
                $currentActor = LockAdministratorForAccountWrite::authorize($request, $actor);
                $account = new User([
                    'name' => trim($validated['name']),
                    'email' => $email,
                    'password_hash' => Str::random(64),
                ]);
                $account->forceFill([
                    'role' => $validated['role'],
                    'account_status' => 'active',
                    'email_verified_at' => null,
                ])->saveOrFail();
                $employeeCode = WriteStaffProfile::register($account, UserRole::from($validated['role']), $validated);
                $this->audit($currentActor, $account, 'account.created', null, [
                    'name' => $account->name,
                    'email' => $account->email,
                    'role' => $account->supportedRole()?->value,
                    'account_status' => $account->account_status,
                    'employee_code' => $employeeCode,
                ]);

                return $account;
            });
        } catch (QueryException $exception) {
            $this->throwWriteConflict($exception);
            throw $exception;
        }

        return $this->resendSetup($request, $account);
    }

    public function update(Request $request, User $account): RedirectResponse
    {
        $actor = $this->authorizeAdministrator($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'string', 'email', 'max:254'],
            ...WriteStaffProfile::rules($request, $account->supportedRole(), $account),
        ]);
        $email = trim($validated['email']);
        $this->ensureUniqueEmail($email, $account);

        try {
            $emailChanged = DB::transaction(function () use ($request, $actor, $account, $validated, $email): bool {
                $currentActor = LockAdministratorForAccountWrite::authorize($request, $actor);
                $account = User::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
                $old = ['name' => $account->name, 'email' => $account->email];
                $emailChanged = Str::lower($account->email) !== Str::lower($email);
                if ($account->email !== $email) {
                    Password::broker()->deleteToken($account);
                }
                if ($emailChanged) {
                    $account->email_verified_at = null;
                }
                $account->fill(['name' => trim($validated['name']), 'email' => $email]);
                $staffChanges = WriteStaffProfile::update($account, $validated);
                if ($account->isDirty()) {
                    $account->saveOrFail();
                }
                if ($account->wasChanged() || $staffChanges !== []) {
                    $this->audit($currentActor, $account, 'account.updated', $old, [
                        'name' => $account->name,
                        'email' => $account->email,
                        'staff_fields_changed' => implode(', ', $staffChanges),
                    ]);
                }

                return $emailChanged;
            });
        } catch (QueryException $exception) {
            $this->throwWriteConflict($exception);
            throw $exception;
        }

        if ($emailChanged) {
            $account->refresh();
            try {
                $account->sendEmailVerificationNotification();
            } catch (Throwable $exception) {
                report($exception);

                return to_route('admin.accounts')->with('account_notice', 'Account updated, but verification email delivery failed. The user can request a new link.');
            }
        }

        return to_route('admin.accounts')->with('account_notice', 'Account updated.');
    }

    public function resendSetup(Request $request, User $account): RedirectResponse
    {
        $actor = $this->authorizeAdministrator($request);

        return DB::transaction(function () use ($request, $actor, $account): RedirectResponse {
            LockAdministratorForAccountWrite::authorize($request, $actor);
            $current = User::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($current->account_status === 'active' && (! $current->hasVerifiedEmail() || $current->password_set_at === null), 422);

            $cache = $this->resendCache();
            $key = $this->resendKey($current);
            $availableAt = now()->addSeconds(180)->getTimestamp();
            if (! $cache->add($key, $availableAt, 180)) {
                return to_route('admin.accounts')->with('account_notice', 'Please wait three minutes before requesting another setup email.');
            }

            return $this->sendSetupNotifications($current);
        });
    }

    private function resendKey(User $account): string
    {
        return 'account-setup-resend:'.hash('sha256', DB::connection()->getDatabaseName().':'.$account->user_id);
    }

    private function resendCache(): Repository
    {
        return Cache::store(app()->environment('testing') ? 'array' : 'file');
    }

    private function authorizeAdministrator(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Admin && $actor->account_status === 'active' && $actor->hasVerifiedEmail(), 403);

        return $actor;
    }

    private function ensureUniqueEmail(string $email, ?User $except = null): void
    {
        $exists = User::query()->whereRaw('LOWER(email) = LOWER(?)', [$email])
            ->when($except, fn ($query) => $query->where('user_id', '!=', $except->getKey()))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['email' => 'This email address is already in use.']);
        }
    }

    private function throwWriteConflict(QueryException $exception): void
    {
        $detail = $exception->errorInfo[2] ?? '';
        if (($exception->errorInfo[0] ?? null) === '23503' && str_contains($detail, 'zone')) {
            throw ValidationException::withMessages(['zone_id' => 'Select an existing zone.']);
        }
        if (($exception->errorInfo[0] ?? null) !== '23505') {
            return;
        }
        foreach ([
            'uq_system_users_email_ci' => ['email', 'This email address is already in use.'],
            'company_staff_nic_key' => ['nic', 'This NIC is already in use.'],
            'vehicles_number_key' => ['vehicle_number', 'This registration number is already in use.'],
            'uq_company_staff_employee_code' => ['role', 'An employee code conflicted. Please retry.'],
        ] as $constraint => [$field, $message]) {
            if (str_contains($detail, $constraint)) {
                throw ValidationException::withMessages([$field => $message]);
            }
        }
    }

    /**
     * @param  array<string, string|null>|null  $old
     * @param  array<string, string|null>  $new
     */
    private function audit(User $actor, User $account, string $action, ?array $old, array $new): void
    {
        DB::table('iomdms.audit_logs')->insert([
            'actor_user_id' => $actor->getKey(),
            'action' => $action,
            'entity_type' => 'system_users',
            'entity_id' => $account->getKey(),
            'old_values' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($new, JSON_THROW_ON_ERROR),
        ]);
    }

    private function sendSetupNotifications(User $account): RedirectResponse
    {
        try {
            $status = $account->password_set_at === null
                ? Password::broker()->sendResetLink(['email' => $account->email])
                : Password::RESET_LINK_SENT;
            if ($status !== Password::RESET_LINK_SENT) {
                return to_route('admin.accounts')->with('account_notice', 'Account saved, but the password setup link was not sent. Retry from the account list.');
            }
            if ($account->password_set_at !== null && ! $account->hasVerifiedEmail()) {
                $account->sendEmailVerificationNotification();
            }
        } catch (Throwable $exception) {
            report($exception);

            return to_route('admin.accounts')->with('account_notice', 'Account saved, but setup email delivery failed. Retry from the account list.');
        }

        return to_route('admin.accounts')->with('account_notice', 'Account saved. Password setup and verification links were requested.');
    }
}
