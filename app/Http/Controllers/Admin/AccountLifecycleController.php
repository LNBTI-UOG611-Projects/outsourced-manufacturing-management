<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountLifecycleController extends Controller
{
    public function show(Request $request, User $account): JsonResponse
    {
        $this->authorizeAdministrator($request);

        return response()->json(['warnings' => $this->responsibilityWarnings($account)]);
    }

    public function update(Request $request, User $account): RedirectResponse
    {
        $actor = $this->authorizeAdministrator($request);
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

        DB::transaction(function () use ($actor, $account, $validated, $reason): void {
            // Serialize Admin status changes before checking the last active Admin.
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $currentActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            abort_unless($currentActor instanceof User && $currentActor->supportedRole() === UserRole::Admin && $currentActor->account_status === 'active' && $currentActor->hasVerifiedEmail(), 403);
            $target = User::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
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

        return to_route('admin.accounts')->with('account_notice', $validated['target_status'] === 'active' ? 'Account activated. Staff profile status was not changed.' : 'Account deactivated. Existing sessions are revoked on their next request.');
    }

    private function authorizeAdministrator(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Admin && $actor->account_status === 'active' && $actor->hasVerifiedEmail(), 403);

        return $actor;
    }

    /** @return list<string> */
    private function responsibilityWarnings(User $account): array
    {
        $warnings = [];
        $id = $account->getKey();
        if ($account->supportedRole() === UserRole::Driver) {
            $count = DB::table('iomdms.route_assignments')->where('delivery_staff_id', $id)->whereIn('status', ['scheduled', 'in_progress'])->count();
            if ($count > 0) {
                $warnings[] = "$count scheduled or in-progress route assignment(s) require Supervisor review.";
            }
            $warnings[] = 'Unresolved stock custody cannot be determined here; authorized operational staff must review handovers and discrepancies.';
        }
        if ($account->supportedRole() === UserRole::Supervisor || $account->supportedRole() === UserRole::Manager) {
            $column = $account->supportedRole() === UserRole::Supervisor ? 'supervisor_id' : 'manager_id';
            $count = DB::table('iomdms.supervisor_zone_assignments')->where($column, $id)->whereIn('status', ['scheduled', 'active'])->count();
            if ($count > 0) {
                $warnings[] = "$count scheduled or active zone assignment(s) require review.";
            }
        }
        if ($account->supportedRole() === UserRole::Worker) {
            $count = DB::table('iomdms.stocks')->where('outside_worker_id', $id)->whereIn('status', ['planned', 'in_progress'])->count();
            if ($count > 0) {
                $warnings[] = "$count planned or in-progress stock commitment(s) require Supervisor review.";
            }
            $warnings[] = 'Individual stock item custody requires authorized manufacturing review.';
        }

        return $warnings;
    }
}
