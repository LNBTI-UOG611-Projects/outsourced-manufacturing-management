<?php

namespace App\Accounts;

use App\Actions\StaffOnboarding;
use App\Http\Middleware\EnforceActiveAccountSession;
use App\Models\User;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

final class SupervisorStaffAccess
{
    public const ROLES = ['outside_worker', 'delivery_staff'];

    public function actor(Request $request, bool $lock = false): User
    {
        $actor = User::query()->when($lock, fn (Builder $query) => $query->sharedLock())->find($request->user()?->getAuthIdentifier());
        abort_unless($actor instanceof User && $actor->supportedRole() === UserRole::Supervisor
            && EnforceActiveAccountSession::matchesSession($request, $actor)
            && StaffOnboarding::ready($actor, 'completed'), 403);

        return $actor;
    }

    public function currentAssignments(User $actor): QueryBuilder
    {
        $today = AssignmentPeriod::today();

        return AssignmentPeriod::query($today, $today)->where('supervisor_id', $actor->getKey())->where('status', 'active');
    }

    /** @return Builder<User> */
    public function query(User $actor): Builder
    {
        return AccountDirectory::query()->whereIn('system_users.role', self::ROLES)
            ->where('system_users.account_status', 'active')->whereRaw(StaffOnboarding::completedStatusSql('staff', 'system_users', true))->whereNotNull('system_users.email_verified_at')
            ->whereNotNull('system_users.password_set_at')->when(StaffOnboarding::photoRequired(), fn ($query) => $query->whereNotNull('system_users.profile_pic'))
            ->where(fn (Builder $zones) => $zones
                ->where(fn (Builder $workers) => $workers->where('system_users.role', 'outside_worker')
                    ->whereIn('worker_profile.zone_id', $this->currentAssignments($actor)->select('zone_id')))
                ->orWhere(fn (Builder $drivers) => $drivers->where('system_users.role', 'delivery_staff')
                    ->whereIn('driver_profile.zone_id', $this->currentAssignments($actor)->select('zone_id'))));
    }

    public function verified(User $account): bool
    {
        return StaffOnboarding::ready($account, 'completed') && StaffOnboarding::verified($account);
    }

    /**
     * Resolve the same per-account readiness checks in one directory query.
     * Photo existence remains a filesystem check when photos are required.
     *
     * @param  Builder<User>  $query
     * @return Collection<int, User>
     */
    public function verifiedAccounts(Builder $query): Collection
    {
        return $this->verifiedQuery($query)->get()
            ->filter(fn (User $account): bool => ! StaffOnboarding::photoRequired($account) || StaffOnboarding::hasPhoto($account));
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function verifiedQuery(Builder $query): Builder
    {
        return (clone $query)->whereRaw("btrim(staff.employee_code) <> ''")
            ->where(fn (Builder $profiles) => $profiles
                ->where(fn (Builder $workers) => $workers->where('system_users.role', UserRole::Worker->value)
                    ->whereNotNull('worker_zone.zone_id')->whereRaw("btrim(worker_profile.address) <> ''")
                    ->whereBetween('worker_profile.latitude', [-90, 90])->whereBetween('worker_profile.longitude', [-180, 180]))
                ->orWhere(fn (Builder $drivers) => $drivers->where('system_users.role', UserRole::Driver->value)
                    ->whereNotNull('driver_zone.zone_id')->whereRaw("btrim(vehicle.number) <> ''")));
    }

    public function target(Request $request, User $account): User
    {
        $target = $this->query($this->actor($request))->where('system_users.user_id', $account->getKey())->firstOrFail();
        abort_unless($this->verified($target), 404);

        return $target;
    }
}
