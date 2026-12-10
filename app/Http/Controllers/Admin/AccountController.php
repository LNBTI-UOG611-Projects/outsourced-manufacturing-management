<?php

namespace App\Http\Controllers\Admin;

use App\Actions\LockAdministratorForAccountWrite;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AccountController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeAdministrator($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:160'],
            'role' => ['nullable', Rule::in(array_column(UserRole::cases(), 'value'))],
            'status' => ['nullable', Rule::in(['active', 'deactivated'])],
        ]);

        $query = User::query()
            ->leftJoin('iomdms.company_staff as staff', 'staff.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.managers as manager_profile', 'manager_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.supervisors as supervisor_profile', 'supervisor_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.delivery_staff as driver_profile', 'driver_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.outside_workers as worker_profile', 'worker_profile.user_id', '=', 'system_users.user_id')
            ->leftJoin('iomdms.zones as worker_zone', 'worker_zone.zone_id', '=', 'worker_profile.zone_id')
            ->select([
                'system_users.user_id', 'system_users.name', 'system_users.email', 'system_users.role',
                'system_users.account_status', 'system_users.email_verified_at',
                'staff.employee_code', 'staff.contact_no', 'staff.status as staff_status',
                'driver_profile.licence_no', 'worker_zone.zone_name as worker_zone_name',
            ])
            ->selectRaw("CASE
                WHEN system_users.role = 'admin' THEN 'not_required'
                WHEN staff.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'manager' AND manager_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'supervisor' AND supervisor_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'delivery_staff' AND driver_profile.user_id IS NULL THEN 'incomplete'
                WHEN system_users.role = 'outside_worker' AND worker_profile.user_id IS NULL THEN 'incomplete'
                WHEN staff.status = 'inactive' THEN 'inactive'
                ELSE 'complete' END AS profile_state");
        if (filled($filters['search'] ?? null)) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($filters['search']));
            $query->where(fn ($accounts) => $accounts
                ->where('system_users.name', 'ilike', '%'.$escaped.'%')
                ->orWhere('system_users.email', 'ilike', '%'.$escaped.'%'));
        }
        if (filled($filters['role'] ?? null)) {
            $query->where('system_users.role', $filters['role']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('system_users.account_status', $filters['status']);
        }

        return Inertia::render('admin/user-accounts', [
            'accounts' => $query->orderBy('system_users.name')->orderBy('system_users.user_id')->paginate(15)->withQueryString(),
            'filters' => [
                'search' => $filters['search'] ?? '',
                'role' => $filters['role'] ?? '',
                'status' => $filters['status'] ?? '',
            ],
            'roles' => array_map(fn (UserRole $role): array => [
                'value' => $role->value,
                'label' => $role->name,
            ], UserRole::cases()),
            'notice' => $request->session()->get('account_notice'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->authorizeAdministrator($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'role' => ['required', Rule::in(array_column(UserRole::cases(), 'value'))],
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
                $this->audit($currentActor, $account, 'account.created', null, [
                    'name' => $account->name,
                    'email' => $account->email,
                    'role' => $account->supportedRole()?->value,
                    'account_status' => $account->account_status,
                ]);

                return $account;
            });
        } catch (QueryException $exception) {
            $this->throwEmailConflict($exception);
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
                if ($account->isDirty()) {
                    $account->saveOrFail();
                    $this->audit($currentActor, $account, 'account.updated', $old, [
                        'name' => $account->name,
                        'email' => $account->email,
                    ]);
                }

                return $emailChanged;
            });
        } catch (QueryException $exception) {
            $this->throwEmailConflict($exception);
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
            abort_unless($current->account_status === 'active' && ! $current->hasVerifiedEmail(), 422);

            return $this->sendSetupNotifications($current);
        });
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

    private function throwEmailConflict(QueryException $exception): void
    {
        if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'uq_system_users_email_ci')) {
            throw ValidationException::withMessages(['email' => 'This email address is already in use.']);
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
            $status = Password::broker()->sendResetLink(['email' => $account->email]);
            if ($status !== Password::RESET_LINK_SENT) {
                return to_route('admin.accounts')->with('account_notice', 'Account saved, but the password setup link was not sent. Retry from the account list.');
            }
            $account->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);

            return to_route('admin.accounts')->with('account_notice', 'Account saved, but setup email delivery failed. Retry from the account list.');
        }

        return to_route('admin.accounts')->with('account_notice', 'Account saved. Password setup and verification links were requested.');
    }
}
