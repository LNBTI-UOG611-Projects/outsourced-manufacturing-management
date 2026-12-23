<?php

namespace App\Accounts;

use App\Actions\StaffOnboarding;
use App\Actions\WriteStaffProfile;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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

    /**
     * @param  Builder<User>  $query
     * @return Collection<int, User>
     */
    public function eligibleAccounts(Builder $query): Collection
    {
        $query->whereIn('system_users.role', self::ROLES)
            ->whereExists(fn ($staff) => $staff->selectRaw('1')->from('iomdms.company_staff as eligible_staff')
                ->join('iomdms.system_users as eligible_account', 'eligible_account.user_id', '=', 'eligible_staff.user_id')
                ->whereColumn('eligible_staff.user_id', 'system_users.user_id')
                ->whereRaw(StaffOnboarding::completedStatusSql('eligible_staff', 'eligible_account', true)))
            ->where(function ($roles): void {
                foreach (self::ROLES as $value) {
                    $roles->orWhere(fn ($role) => $role->where('system_users.role', $value)
                        ->whereExists(fn ($profile) => $profile->selectRaw('1')
                            ->from('iomdms.'.WriteStaffProfile::table(UserRole::from($value)).' as eligible_profile')
                            ->whereColumn('eligible_profile.user_id', 'system_users.user_id')));
                }
            });

        return StaffOnboarding::verifiedAccounts($query->select([
            'system_users.user_id', 'system_users.name', 'system_users.email', 'system_users.role',
            'system_users.email_verified_at', 'system_users.password_set_at', 'system_users.profile_pic',
        ])->get());
    }

    public function target(User $account, bool $lock = false): void
    {
        abort_unless($this->eligible($account, $lock), 404);
    }
}
