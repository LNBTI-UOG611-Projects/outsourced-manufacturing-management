<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql'
            || in_array(DB::scalar('SELECT current_database()'), ['iomdms', 'iomdms_vismal_demo'], true)) {
            throw new RuntimeException('Identity migration requires PostgreSQL and cannot alter the preserved development or demo database.');
        }
        DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
        DB::statement('LOCK TABLE iomdms.system_users, iomdms.company_staff, iomdms.delivery_staff IN ACCESS EXCLUSIVE MODE');
        $legacyUsers = ! Schema::hasColumn('iomdms.system_users', 'password_set_at');
        $legacyStaff = Schema::hasColumn('iomdms.company_staff', 'status');
        $legacyDrivers = ! Schema::hasColumn('iomdms.delivery_staff', 'zone_id');
        $plan = config('iomdms.identity_backfill', []);
        if (! is_array($plan)) {
            throw new RuntimeException('The identity backfill plan must be a JSON object.');
        }
        $users = DB::table('iomdms.system_users')->get();
        $staff = DB::table('iomdms.company_staff')->get();
        $drivers = DB::table('iomdms.delivery_staff')->get();
        if ($legacyUsers && $users->isNotEmpty()) {
            $this->requireMappings($plan, 'users', array_values($users->map(static fn (stdClass $row): string => $row->user_id)->all()));
            Validator::make($plan, [
                'users.*.password_set_at' => ['present', 'nullable', 'date'],
                'users.*.account_status' => ['required', Rule::in(['active', 'deactivated'])],
            ])->validate();
            foreach ($users as $user) {
                if ($plan['users'][$user->user_id]['account_status'] !== $user->account_status
                    && $plan['users'][$user->user_id]['account_status'] !== 'deactivated') {
                    throw new RuntimeException('An identity upgrade may preserve or deactivate an account, but cannot reactivate it.');
                }
            }
        }
        if ($legacyStaff && $staff->isNotEmpty()) {
            $this->requireMappings($plan, 'staff', array_values($staff->map(static fn (stdClass $row): string => $row->user_id)->all()));
            if (($plan['acknowledge_legacy_staff_status_removal'] ?? false) !== true) {
                throw new RuntimeException('Explicitly acknowledge removal of the legacy staff status.');
            }
            Validator::make($plan, [
                'staff.*.onboarding_status' => ['required', Rule::in(['pending', 'completed'])],
                'staff.*.onboarding_completed_at' => ['present', 'nullable', 'date'],
            ])->validate();
            foreach ($staff as $row) {
                $mapping = $plan['staff'][$row->user_id];
                if (($mapping['onboarding_status'] === 'completed') !== ($mapping['onboarding_completed_at'] !== null)) {
                    throw new RuntimeException('Completed onboarding requires a timestamp; pending onboarding requires a null timestamp.');
                }
                $user = $users->firstWhere('user_id', $row->user_id);
                $status = $legacyUsers ? $plan['users'][$row->user_id]['account_status'] : $user->account_status;
                if ($row->status === 'inactive' && $status !== 'deactivated') {
                    throw new RuntimeException('Inactive legacy staff must remain deactivated in the identity backfill.');
                }
                $passwordSet = $legacyUsers ? $plan['users'][$row->user_id]['password_set_at'] : $user->password_set_at;
                if ($mapping['onboarding_status'] === 'completed' && ($passwordSet === null || $user->email_verified_at === null)) {
                    throw new RuntimeException('Completed legacy onboarding requires verified email and an explicitly established password.');
                }
            }
        }
        if ($legacyDrivers && $drivers->isNotEmpty()) {
            $this->requireMappings($plan, 'drivers', array_values($drivers->map(static fn (stdClass $row): string => $row->user_id)->all()));
            Validator::make($plan, [
                'drivers.*.zone_id' => ['required', 'uuid', Rule::exists(DB::getDefaultConnection().'.iomdms.zones', 'zone_id')],
            ])->validate();
        }

        DB::statement('ALTER TABLE iomdms.system_users ADD COLUMN IF NOT EXISTS password_set_at TIMESTAMPTZ, ALTER COLUMN account_status SET DEFAULT \'active\'');
        $type = DB::table('information_schema.columns')->where('table_schema', 'iomdms')
            ->where('table_name', 'system_users')->where('column_name', 'email_verified_at')->value('data_type');
        if ($type === 'timestamp without time zone') {
            DB::statement("ALTER TABLE iomdms.system_users ALTER COLUMN email_verified_at TYPE TIMESTAMPTZ USING email_verified_at AT TIME ZONE 'UTC'");
        }
        DB::statement("ALTER TABLE iomdms.company_staff ADD COLUMN IF NOT EXISTS onboarding_status VARCHAR(40) NOT NULL DEFAULT 'pending', ADD COLUMN IF NOT EXISTS onboarding_completed_at TIMESTAMPTZ");
        DB::statement('ALTER TABLE iomdms.delivery_staff ADD COLUMN IF NOT EXISTS zone_id UUID');
        if ($legacyUsers) {
            foreach ($users as $user) {
                $mapping = $plan['users'][$user->user_id];
                $revoked = $mapping['account_status'] !== $user->account_status;
                DB::table('iomdms.system_users')->where('user_id', $user->user_id)->update([
                    ...$mapping,
                    ...($revoked ? ['remember_token' => Str::random(60)] : []),
                ]);
                if ($revoked) {
                    DB::table('public.password_reset_tokens')->where('email', $user->email)->delete();
                }
                if ($mapping['account_status'] !== $user->account_status) {
                    DB::table('iomdms.audit_logs')->insert([
                        'actor_user_id' => null, 'entity_type' => 'system_users', 'entity_id' => $user->user_id,
                        'action' => 'account.deactivated',
                        'old_values' => json_encode(['account_status' => $user->account_status], JSON_THROW_ON_ERROR),
                        'new_values' => json_encode(['account_status' => 'deactivated', 'reason' => 'Reviewed identity migration'], JSON_THROW_ON_ERROR),
                    ]);
                }
            }
        }
        if ($legacyStaff) {
            foreach ($staff as $row) {
                DB::table('iomdms.company_staff')->where('user_id', $row->user_id)->update($plan['staff'][$row->user_id]);
            }
            DB::statement('ALTER TABLE iomdms.company_staff DROP COLUMN status RESTRICT');
        }
        if ($legacyDrivers) {
            foreach ($drivers as $driver) {
                DB::table('iomdms.delivery_staff')->where('user_id', $driver->user_id)->update($plan['drivers'][$driver->user_id]);
            }
        }
        foreach ([
            'ck_company_staff_onboarding_status' => "CHECK (onboarding_status IN ('pending', 'completed'))",
            'ck_company_staff_onboarding_completion' => "CHECK ((onboarding_status = 'pending' AND onboarding_completed_at IS NULL) OR (onboarding_status = 'completed' AND onboarding_completed_at IS NOT NULL))",
        ] as $name => $definition) {
            if (! DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'iomdms.company_staff'::regclass AND conname = ?)", [$name])) {
                DB::statement('ALTER TABLE iomdms.company_staff ADD CONSTRAINT '.$name.' '.$definition);
            }
        }
        DB::statement('ALTER TABLE iomdms.delivery_staff ALTER COLUMN zone_id SET NOT NULL');
        if (! DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'iomdms.delivery_staff'::regclass AND conname = 'fk_delivery_staff_zone')")) {
            DB::statement('ALTER TABLE iomdms.delivery_staff ADD CONSTRAINT fk_delivery_staff_zone FOREIGN KEY (zone_id) REFERENCES iomdms.zones (zone_id) ON DELETE RESTRICT');
        }
        DB::statement('CREATE INDEX IF NOT EXISTS idx_delivery_staff_zone_id ON iomdms.delivery_staff (zone_id)');
        foreach (['manager' => 'MGR', 'supervisor' => 'SP', 'worker' => 'OW', 'driver' => 'DS'] as $role => $prefix) {
            $sequence = 'iomdms.'.$role.'_employee_code_seq';
            $highest = DB::scalar('SELECT coalesce(max(substring(employee_code FROM ?::integer)::numeric), 0)::text FROM iomdms.company_staff WHERE employee_code ~ ?', [strlen($prefix) + 1, '^'.$prefix.'[0-9]+$']);
            if (DB::scalar('SELECT ?::numeric >= 9223372036854775807', [$highest])) {
                throw new RuntimeException('An employee-code namespace is exhausted. No codes were changed.');
            }
            $next = DB::scalar('SELECT (?::bigint + 1)::text', [$highest]);
            if (DB::scalar('SELECT to_regclass(?) IS NULL', [$sequence])) {
                DB::statement('CREATE SEQUENCE '.$sequence.' AS BIGINT START WITH '.$next.' NO CYCLE CACHE 1');
            } else {
                $compatible = DB::scalar("SELECT seqtypid = 'bigint'::regtype AND seqincrement = 1 AND seqmin = 1 AND seqcache = 1 AND NOT seqcycle FROM pg_sequence WHERE seqrelid = ?::regclass", [$sequence]);
                if (! $compatible) {
                    throw new RuntimeException('An employee-code sequence is incompatible.');
                }
                $behind = DB::scalar('SELECT last_value::numeric + CASE WHEN is_called THEN 1 ELSE 0 END <= ?::numeric FROM '.$sequence, [$highest]);
                if ($behind) {
                    DB::statement('ALTER SEQUENCE '.$sequence.' RESTART WITH '.$next);
                }
            }
        }
    }

    /** @param array<string, mixed> $plan
     * @param  list<string>  $ids
     */
    private function requireMappings(array $plan, string $section, array $ids): void
    {
        $mapping = $plan[$section] ?? null;
        if (! is_array($mapping)) {
            throw new RuntimeException('A reviewed backfill plan is required for legacy '.$section.'.');
        }
        $mapped = array_keys($mapping);
        sort($mapped);
        sort($ids);
        if ($mapped !== $ids) {
            throw new RuntimeException('The backfill plan must identify every existing '.$section.' record exactly once.');
        }
        $fields = match ($section) {
            'users' => ['password_set_at', 'account_status'],
            'staff' => ['onboarding_status', 'onboarding_completed_at'],
            'drivers' => ['zone_id'],
            default => throw new RuntimeException('Unsupported backfill section.'),
        };
        foreach ($mapping as $entry) {
            if (! is_array($entry) || array_diff(array_keys($entry), $fields) !== []) {
                throw new RuntimeException('The backfill plan contains unsupported fields.');
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Identity contract upgrades are forward-only. Restore a verified backup instead of recreating obsolete staff state.');
    }
};
