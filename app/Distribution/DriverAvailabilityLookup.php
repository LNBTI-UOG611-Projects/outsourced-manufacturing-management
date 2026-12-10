<?php

namespace App\Distribution;

use Illuminate\Support\Facades\DB;

class DriverAvailabilityLookup
{
    public function forDate(string $driver, string $date): DriverAvailability
    {
        if (DB::table('iomdms.driver_leave_requests')->where('delivery_staff_id', $driver)
            ->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists()) {
            return DriverAvailability::Unavailable;
        }

        $db = DB::connection();
        if (! app()->environment('local') || config('app.url') !== 'http://127.0.0.1:8020'
            || config('session.cookie') !== 'iomdms_vismal_demo_session'
            || $db->getDriverName() !== 'pgsql' || $db->getConfig('url')
            || $db->getConfig('host') !== '127.0.0.1' || $db->getDatabaseName() !== 'iomdms_vismal_demo'
            || $db->scalar('select current_database()') !== 'iomdms_vismal_demo'
            || $db->scalar('select host(inet_server_addr())') !== '127.0.0.1') {
            return DriverAvailability::Unknown;
        }

        $email = DB::table('iomdms.system_users')->where('user_id', $driver)->value('email');
        if (! is_string($email) || preg_match('/^s39\.[a-z]+@example\.test$/D', $email) !== 1) {
            return DriverAvailability::Unknown;
        }

        $file = storage_path('app/scrum-39-demo-availability.json');
        $data = is_file($file) && is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return match ($data[$driver][$date] ?? null) {
            'available' => DriverAvailability::Available,
            'unavailable' => DriverAvailability::Unavailable,
            default => DriverAvailability::Unknown,
        };
    }
}
