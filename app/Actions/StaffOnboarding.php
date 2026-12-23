<?php

namespace App\Actions;

use App\Models\User;
use App\UserRole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StaffOnboarding
{
    /**
     * Read-only directory verification; mutation checks still use the locked account.
     *
     * @param  Collection<int, User>  $accounts
     * @return Collection<int, User>
     */
    public static function verifiedAccounts(Collection $accounts): Collection
    {
        $candidates = $accounts->filter(static fn (User $user): bool => $user->hasVerifiedEmail()
            && $user->password_set_at !== null && $user->supportedRole() !== null
            && (! self::photoRequired($user) || self::hasPhoto($user)));
        $workers = $candidates->filter(static fn (User $user): bool => $user->supportedRole() === UserRole::Worker)->modelKeys();
        $located = $workers === [] ? [] : DB::table('iomdms.outside_workers')->whereIn('user_id', $workers)
            ->whereBetween('latitude', [-90, 90])->whereBetween('longitude', [-180, 180])->pluck('user_id')->all();

        return $candidates->filter(static fn (User $user): bool => $user->supportedRole() !== UserRole::Worker
            || in_array($user->getKey(), $located, true));
    }

    public static function photoRequired(?User $user = null): bool
    {
        return $user?->supportedRole() === UserRole::Admin || config('onboarding.profile_photo_required', true) === true;
    }

    /**
     * @param  literal-string  $staff
     * @param  literal-string  $account
     * @return literal-string
     */
    public static function completedStatusSql(string $staff = 'staff', string $account = 'account', bool $requireTimestamp = false): string
    {
        foreach ([$staff, $account] as $alias) {
            if (! preg_match('/\A[a-z_]+\z/D', $alias)) {
                throw new \InvalidArgumentException('Onboarding SQL aliases must be internal identifiers.');
            }
        }
        $completed = "$staff.onboarding_status = 'completed'".($requireTimestamp ? " AND $staff.onboarding_completed_at IS NOT NULL" : '');
        $location = "($account.role <> 'outside_worker' OR EXISTS (SELECT 1 FROM iomdms.outside_workers location_profile
            WHERE location_profile.user_id = $account.user_id
            AND location_profile.latitude BETWEEN -90 AND 90 AND location_profile.longitude BETWEEN -180 AND 180))";
        if (self::photoRequired()) {
            return "(($completed) AND $location)";
        }

        return "($location AND (($completed) OR ($staff.onboarding_status = 'pending'
            AND $account.account_status = 'active' AND $account.email_verified_at IS NOT NULL
            AND $account.password_set_at IS NOT NULL AND btrim($staff.employee_code) <> ''
            AND btrim($staff.contact_no) <> '' AND btrim($staff.nic) <> ''
            AND (
                ($account.role = 'manager' AND EXISTS (SELECT 1 FROM iomdms.managers op WHERE op.user_id = $account.user_id))
                OR ($account.role = 'supervisor' AND EXISTS (SELECT 1 FROM iomdms.supervisors op WHERE op.user_id = $account.user_id))
                OR ($account.role = 'outside_worker' AND EXISTS (SELECT 1 FROM iomdms.outside_workers op
                    JOIN iomdms.zones oz ON oz.zone_id = op.zone_id WHERE op.user_id = $account.user_id
                    AND btrim(op.address) <> '' AND op.latitude BETWEEN -90 AND 90 AND op.longitude BETWEEN -180 AND 180))
                OR ($account.role = 'delivery_staff' AND EXISTS (SELECT 1 FROM iomdms.delivery_staff op
                    JOIN iomdms.zones oz ON oz.zone_id = op.zone_id
                    JOIN iomdms.vehicles ov ON ov.owner_delivery_staff_id = op.user_id
                    WHERE op.user_id = $account.user_id AND btrim(op.licence_no) <> '' AND btrim(ov.number) <> ''))
            ))))";
    }

    public static function verified(User $user): bool
    {
        if (! $user->hasVerifiedEmail() || $user->password_set_at === null) {
            return false;
        }
        if (self::photoRequired($user) && ! self::hasPhoto($user)) {
            return false;
        }
        if ($user->supportedRole() !== UserRole::Worker) {
            return $user->supportedRole() !== null;
        }

        return DB::table('iomdms.outside_workers')->where('user_id', $user->user_id)
            ->whereBetween('latitude', [-90, 90])->whereBetween('longitude', [-180, 180])->exists();
    }

    public static function photoPath(User $user): ?string
    {
        $path = $user->profile_pic;

        return is_string($path) && preg_match(
            '~\Astaff-photos/'.preg_quote($user->user_id, '~').'/[a-f0-9-]+\.(?:jpg|png|webp)\z~D', $path
        ) === 1 ? $path : null;
    }

    public static function hasPhoto(User $user): bool
    {
        $path = self::photoPath($user);

        return $path !== null && Storage::disk('local')->exists($path);
    }

    public static function ready(User $user, ?string $requiredStatus = null): bool
    {
        $role = $user->supportedRole();
        if ($user->account_status !== 'active' || ! $user->hasVerifiedEmail() || $role === null) {
            return false;
        }
        if ($role === UserRole::Admin) {
            return true;
        }
        if ($user->password_set_at === null) {
            return false;
        }

        $query = DB::table('iomdms.company_staff as staff')
            ->join('iomdms.'.WriteStaffProfile::table($role).' as profile', 'profile.user_id', '=', 'staff.user_id')
            ->where('staff.user_id', $user->user_id)
            ->whereRaw("btrim(staff.employee_code) <> ''");
        if ($requiredStatus === 'completed') {
            $query->join('iomdms.system_users as onboarding_account', 'onboarding_account.user_id', '=', 'staff.user_id')
                ->whereRaw(self::completedStatusSql('staff', 'onboarding_account'));
        } elseif ($requiredStatus !== null) {
            $query->where('staff.onboarding_status', $requiredStatus);
        }

        if ($role === UserRole::Worker || $role === UserRole::Driver) {
            $query->join('iomdms.zones as zone', 'zone.zone_id', '=', 'profile.zone_id');
        }
        if ($role === UserRole::Worker) {
            $query->whereRaw("btrim(profile.address) <> ''")
                ->whereBetween('profile.latitude', [-90, 90])
                ->whereBetween('profile.longitude', [-180, 180]);
        }
        if ($role === UserRole::Driver) {
            $query->join('iomdms.vehicles as vehicle', 'vehicle.owner_delivery_staff_id', '=', 'profile.user_id')
                ->whereRaw("btrim(vehicle.number) <> ''");
        }

        return $query->exists();
    }
}
