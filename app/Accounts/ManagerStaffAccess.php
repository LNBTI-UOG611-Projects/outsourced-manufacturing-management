<?php

namespace App\Accounts;

use App\Actions\StaffOnboarding;
use App\Actions\WriteStaffProfile;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ManagerStaffAccess
{
    public const ROLES = ['supervisor', 'outside_worker', 'delivery_staff'];

    public function actor(Request $request, bool $lock = false): User
    {
        $id = $request->user()?->getAuthIdentifier();
        if ($lock) {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        }
        $actor = User::query()->whereKey($id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Manager
            && EnforceActiveAccountSession::matchesSession($request, $actor)
            && StaffOnboarding::ready($actor, 'completed') && StaffOnboarding::verified($actor), 403);

        return $actor;
    }

    public function eligible(User $account, bool $lock = false): bool
    {
        $role = $account->supportedRole();
        if ($role === null || ! in_array($role->value, self::ROLES, true)) {
            return false;
        }
        $staff = DB::table('iomdms.company_staff as staff')->join('iomdms.system_users as account', 'account.user_id', '=', 'staff.user_id')
            ->where('staff.user_id', $account->getKey())->whereRaw(StaffOnboarding::completedStatusSql('staff', 'account', true))
            ->when($lock, fn ($query) => $query->lock('FOR UPDATE OF staff'))->first(['staff.user_id']);
        $profile = DB::table('iomdms.'.WriteStaffProfile::table($role))->where('user_id', $account->getKey())
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return $staff !== null && $profile !== null && StaffOnboarding::verified($account);
    }

    public function target(User $account, bool $lock = false): void
    {
        abort_unless($this->eligible($account, $lock), 404);
    }
}
