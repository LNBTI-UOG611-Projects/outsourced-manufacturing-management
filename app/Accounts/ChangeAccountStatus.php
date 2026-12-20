<?php

namespace App\Accounts;

use App\Actions\LockAdministratorForAccountWrite;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ChangeAccountStatus
{
    public function handle(Request $request, User $account): string
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && in_array($actor->supportedRole(), [UserRole::Admin, UserRole::Manager], true) && $actor->account_status === 'active' && $actor->hasVerifiedEmail(), 403);
        $validated = $request->validate([
            'expected_status' => ['required', Rule::in(['active', 'deactivated'])],
            'target_status' => ['required', Rule::in(['active', 'deactivated'])],
            'confirmed' => ['accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Provide a meaningful reason of at least 10 characters.']);
        }

        DB::transaction(function () use ($request, $actor, $account, $validated, $reason): void {
            if ($actor->supportedRole() === UserRole::Admin) {
                LockAdministratorForAccountWrite::authorize($request, $actor);
            } else {
                app(ManagerStaffAccess::class)->actor($request, lock: true);
            }
            $target = User::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            if ($actor->supportedRole() === UserRole::Manager) {
                app(ManagerStaffAccess::class)->target($target, lock: true);
                if ($validated['target_status'] === 'deactivated' && app(AccountResponsibilities::class)->blockingWarnings($target) !== []) {
                    throw ValidationException::withMessages(['target_status' => 'Resolve outstanding operational responsibilities before deactivating this account.']);
                }
            }
            if ($target->account_status !== $validated['expected_status'] || $target->account_status === $validated['target_status']) {
                throw ValidationException::withMessages(['target_status' => 'Account status changed. Refresh the list and try again.']);
            }
            if ($validated['target_status'] === 'deactivated' && $target->supportedRole() === UserRole::Admin) {
                if ($actor->getKey() === $target->getKey()) {
                    throw ValidationException::withMessages(['target_status' => 'You cannot deactivate your own account.']);
                }
                $activeAdmins = User::query()->where('role', UserRole::Admin->value)->where('account_status', 'active')->count();
                if ($activeAdmins <= 1) {
                    throw ValidationException::withMessages(['target_status' => 'The last active Admin cannot be deactivated.']);
                }
            }

            $oldStatus = $target->account_status;
            $target->account_status = $validated['target_status'];
            if ($target->account_status === 'deactivated') {
                Password::broker()->deleteToken($target);
                $target->remember_token = Str::random(60);
            }
            $target->saveOrFail();
            DB::table('iomdms.audit_logs')->insert([
                'actor_user_id' => $actor->getKey(),
                'action' => $target->account_status === 'active' ? 'account.activated' : 'account.deactivated',
                'entity_type' => 'system_users',
                'entity_id' => $target->getKey(),
                'old_values' => json_encode(['account_status' => $oldStatus], JSON_THROW_ON_ERROR),
                'new_values' => json_encode(['account_status' => $target->account_status, 'reason' => $reason], JSON_THROW_ON_ERROR),
            ]);
        }, 3);

        return $validated['target_status'] === 'active' ? 'Account activated. Staff profile status was not changed.' : 'Account deactivated. Existing sessions are revoked on their next request.';
    }
}
