<?php

namespace App\Actions;

use App\Models\User;
use App\UserRole;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WriteStaffProfile
{
    public static function table(UserRole $role): string
    {
        return match ($role) {
            UserRole::Manager => 'managers',
            UserRole::Supervisor => 'supervisors',
            UserRole::Worker => 'outside_workers',
            UserRole::Driver => 'delivery_staff',
            UserRole::Admin => 'admins',
        };
    }

    /** @return array<string, mixed> */
    public static function rules(Request $request, ?UserRole $role, ?User $account = null): array
    {
        $driver = $role === UserRole::Driver;
        $worker = $role === UserRole::Worker;
        $staff = $role !== null && $role !== UserRole::Admin;
        $requiredOnCreate = $account === null ? 'required' : 'nullable';
        $number = $request->input('vehicle_number');
        if (is_string($number)) {
            $request->merge(['vehicle_number' => Str::upper(trim($number))]);
        }

        $nic = Rule::unique(DB::getDefaultConnection().'.iomdms.company_staff', 'nic');
        if ($account !== null) {
            $nic->ignore($account->user_id, 'user_id');
        }

        return [
            'contact_no' => $staff ? [$requiredOnCreate, 'string', 'max:40', 'regex:/^\+?[0-9][0-9 ()-]*$/D'] : ['missing'],
            'nic' => $staff ? [$requiredOnCreate, 'string', 'max:40', 'alpha_num:ascii', $nic] : ['missing'],
            'description' => $staff ? ['nullable', 'string', 'max:2000'] : ['missing'],
            'zone_id' => $worker || $driver
                ? [$account ? 'sometimes' : 'required', 'required', 'uuid', Rule::exists(DB::getDefaultConnection().'.iomdms.zones', 'zone_id')]
                : ['missing'],
            'address' => $worker ? [$account ? 'sometimes' : 'required', 'required', 'string', 'max:2000'] : ['missing'],
            'licence_no' => $driver ? [$requiredOnCreate, 'string', 'max:100'] : ['missing'],
            'vehicle_number' => $driver && $account === null ? ['required', 'string', 'max:40'] : ['missing'],
            'vehicle_status' => $driver && $account === null ? ['sometimes', Rule::in(['unavailable'])] : ['missing'],
            'employee_code' => ['missing'],
            'onboarding_status' => ['missing'],
            'onboarding_completed_at' => ['missing'],
            'account_status' => ['missing'],
            'email_verified_at' => ['missing'],
            'password_set_at' => ['missing'],
            'password_hash' => ['missing'],
            'password' => ['missing'],
            'password_confirmation' => ['missing'],
            'profile_pic' => ['missing'],
            'latitude' => ['missing'],
            'longitude' => ['missing'],
        ];
    }

    public static function allocateEmployeeCode(Connection $connection, UserRole $role): string
    {
        [$prefix, $sequence] = self::employeeSequence($role);

        return sprintf('%s%06d', $prefix, (int) $connection->scalar(
            'SELECT nextval(CAST(? AS regclass))', ["iomdms.{$sequence}"]
        ));
    }

    public static function employeeCodePreview(UserRole $role): string
    {
        [$prefix, $sequence] = self::employeeSequence($role);
        $next = DB::scalar('SELECT last_value::numeric + CASE WHEN is_called THEN 1 ELSE 0 END FROM iomdms.'.$sequence);

        return sprintf('%s%06d', $prefix, (int) $next);
    }

    /** @return array{string, string} */
    private static function employeeSequence(UserRole $role): array
    {
        return match ($role) {
            UserRole::Manager => ['MGR', 'manager_employee_code_seq'],
            UserRole::Supervisor => ['SP', 'supervisor_employee_code_seq'],
            UserRole::Worker => ['OW', 'worker_employee_code_seq'],
            UserRole::Driver => ['DS', 'driver_employee_code_seq'],
            UserRole::Admin => throw new \LogicException('Admins do not have staff profiles.'),
        };

    }

    /** @param array<string, mixed> $data */
    public static function register(User $account, UserRole $role, array $data): string
    {
        $code = self::allocateEmployeeCode(DB::connection(), $role);
        DB::table('iomdms.company_staff')->insert([
            'user_id' => $account->user_id,
            'employee_code' => $code,
            ...array_intersect_key($data, array_flip(['contact_no', 'nic', 'description'])),
        ]);

        $profile = match ($role) {
            UserRole::Worker => ['zone_id' => $data['zone_id'], 'address' => $data['address']],
            UserRole::Driver => ['zone_id' => $data['zone_id'], 'licence_no' => $data['licence_no'] ?? null],
            default => [],
        };
        DB::table('iomdms.'.self::table($role))->insert(['user_id' => $account->user_id, ...$profile]);

        if ($role === UserRole::Driver) {
            if (DB::table('iomdms.vehicles')->whereRaw('upper(number) = ?', [$data['vehicle_number']])->exists()) {
                throw ValidationException::withMessages(['vehicle_number' => 'This registration number is already in use.']);
            }

            DB::table('iomdms.vehicles')->insert([
                'owner_delivery_staff_id' => $account->user_id,
                'number' => $data['vehicle_number'],
                'status' => 'unavailable',
            ]);
        }

        return $code;
    }

    /** @param array<string, mixed> $data
     * @return list<string>
     */
    public static function update(User $account, array $data): array
    {
        $role = $account->supportedRole();
        if ($role === null || $role === UserRole::Admin) {
            return [];
        }

        $staff = DB::table('iomdms.company_staff')->where('user_id', $account->user_id);
        $staffFields = array_intersect_key($data, array_flip(['contact_no', 'nic', 'description']));
        $profileFields = array_intersect_key($data, array_flip(['zone_id', 'address', 'licence_no']));
        if ($staffFields === [] && $profileFields === []) {
            return [];
        }
        $previous = $staff->lockForUpdate()->first();
        $profile = DB::table('iomdms.'.self::table($role))->where('user_id', $account->user_id);
        $oldProfile = $profile->lockForUpdate()->first();
        if ($previous === null || $oldProfile === null) {
            throw ValidationException::withMessages(['email' => 'This account is missing its staff registration.']);
        }

        $staffFields = array_diff_assoc($staffFields, (array) $previous);
        $profileFields = array_diff_assoc($profileFields, (array) $oldProfile);
        $changed = array_keys([...$staffFields, ...$profileFields]);
        if ($role === UserRole::Worker && $profileFields !== []) {
            $profileFields += ['latitude' => null, 'longitude' => null];
            $staffFields += ['onboarding_status' => 'pending', 'onboarding_completed_at' => null];
        }
        if ($staffFields !== []) {
            $staff->update($staffFields);
        }
        if ($profileFields !== []) {
            $profile->update($profileFields);
        }

        return $changed;
    }
}
