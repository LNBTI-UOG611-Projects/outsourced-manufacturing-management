<?php

namespace App\Accounts;

use App\Actions\StaffOnboarding;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class AccountDirectory
{
    /** @return Builder<User> */
    public static function query(): Builder
    {
        return User::query()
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
                WHEN ".StaffOnboarding::completedStatusSql('staff', 'system_users')." THEN 'complete'
                ELSE 'pending' END AS profile_state");
    }
}
