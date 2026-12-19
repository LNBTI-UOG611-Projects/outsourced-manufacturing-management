<?php

namespace App\Actions;

use App\Models\User;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StaffOnboarding
{
    public static function verified(User $user): bool
    {
        if (! $user->hasVerifiedEmail() || $user->password_set_at === null) {
            return false;
        }
        if (! self::hasPhoto($user)) {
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
            ->whereRaw("btrim(staff.employee_code) <> ''")
            ->when($requiredStatus !== null, fn ($query) => $query->where('staff.onboarding_status', $requiredStatus));

        if ($role === UserRole::Worker || $role === UserRole::Driver) {
            $query->join('iomdms.zones as zone', 'zone.zone_id', '=', 'profile.zone_id');
        }
        if ($role === UserRole::Worker) {
            $query->whereRaw("btrim(profile.address) <> ''");
        }
        if ($role === UserRole::Driver) {
            $query->join('iomdms.vehicles as vehicle', 'vehicle.owner_delivery_staff_id', '=', 'profile.user_id')
                ->whereRaw("btrim(vehicle.number) <> ''");
        }

        return $query->exists();
    }
}
