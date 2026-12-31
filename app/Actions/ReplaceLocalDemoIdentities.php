<?php

namespace App\Actions;

use Illuminate\Database\Connection;
use RuntimeException;

final class ReplaceLocalDemoIdentities
{
    /** @param list<string> $approvedLocalIds */
    public function __construct(private readonly array $approvedLocalIds) {}

    /** @param list<array<string, mixed>> $local
     * @param  array<string, list<array<string, mixed>>>  $source
     * @return array<string, mixed>
     */
    public function upgradePlan(array $local, array $source): array
    {
        $ids = array_column($local, 'user_id');
        $approved = $this->approvedLocalIds;
        sort($ids);
        sort($approved);
        if (count($ids) !== 6 || count(array_unique($approved)) !== 6 || $ids !== $approved) {
            throw new RuntimeException('The six approved demo UUIDs must exactly match existing accounts.');
        }
        foreach (['system_users' => 15, 'company_staff' => 14, 'admins' => 1, 'managers' => 1, 'supervisors' => 2,
            'delivery_staff' => 2, 'outside_workers' => 9, 'worker_qualifications' => 18, 'net_types' => 4, 'zones' => 2] as $table => $count) {
            if (count($source[$table] ?? []) !== $count) {
                throw new RuntimeException('Unexpected source inventory: '.$table);
            }
        }
        $users = [];
        foreach ($local as $user) {
            if (! in_array($user['account_status'], ['active', 'deactivated'], true)
                || in_array($user['user_id'], array_column($source['system_users'], 'user_id'), true)) {
                throw new RuntimeException('Replacement identities or local activation require review.');
            }
            // Preserve unknown legacy establishment state until these explicitly
            // approved, backed-up accounts are removed; never invent a timestamp.
            $users[$user['user_id']] = ['account_status' => $user['account_status'], 'password_set_at' => null];
        }
        foreach (['system_users' => ['user_id', 'email'], 'company_staff' => ['user_id', 'employee_code', 'nic', 'contact_no'],
            'net_types' => ['net_type_id', 'type_name'], 'zones' => ['zone_id', 'zone_name'],
            'worker_qualifications' => ['qualification_id']] as $table => $keys) {
            foreach ($keys as $key) {
                $values = array_map(static fn (array $row): string => mb_strtolower((string) ($row[$key] ?? '')), $source[$table]);
                if (in_array('', $values, true) || count($values) !== count(array_unique($values))) {
                    throw new RuntimeException('Missing or duplicate source '.$table.'.'.$key);
                }
            }
        }
        $pairs = [];
        foreach ($source['worker_qualifications'] as $qualification) {
            if (! in_array($qualification['outside_worker_id'], array_column($source['outside_workers'], 'user_id'), true)
                || ! in_array($qualification['net_type_id'], array_column($source['net_types'], 'net_type_id'), true)) {
                throw new RuntimeException('Qualification dependencies are incomplete.');
            }
            $pairs[] = $qualification['outside_worker_id'].':'.$qualification['net_type_id'];
        }
        if (count($pairs) !== count(array_unique($pairs))) {
            throw new RuntimeException('Duplicate source Worker/Net Type qualification.');
        }
        foreach (['admins' => 'admin', 'managers' => 'manager', 'supervisors' => 'supervisor', 'delivery_staff' => 'delivery_staff', 'outside_workers' => 'outside_worker'] as $table => $role) {
            $expected = array_column(array_filter($source['system_users'], static fn (array $row): bool => $row['role'] === $role), 'user_id');
            $actual = array_column($source[$table], 'user_id');
            sort($expected);
            sort($actual);
            if ($actual !== $expected) {
                throw new RuntimeException('Source role/profile disagreement: '.$table);
            }
        }
        $expectedStaff = array_column(array_filter($source['system_users'], static fn (array $user): bool => $user['role'] !== 'admin'), 'user_id');
        $actualStaff = array_column($source['company_staff'], 'user_id');
        sort($expectedStaff);
        sort($actualStaff);
        if ($expectedStaff !== $actualStaff) {
            throw new RuntimeException('Staff records must belong to every non-Admin and no Admin.');
        }

        return ['users' => $users, 'staff' => [], 'drivers' => []];
    }

    /** @param array<string, list<array<string, mixed>>> $source */
    public function replace(Connection $connection, array $source): void
    {
        if (! UpgradeLegacyLocalIomdms::authorized($connection)) {
            throw new RuntimeException('Replacement requires the validated preservation transaction.');
        }
        $users = array_values($connection->table('iomdms.system_users')->get()->map(static fn ($row): array => (array) $row)->all());
        $this->upgradePlan($users, $source);
        if ((int) $connection->scalar("SELECT count(*) FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid WHERE c.contype='f' AND c.confrelid='iomdms.system_users'::regclass AND t.relnamespace<>'iomdms'::regnamespace") !== 0) {
            throw new RuntimeException('External identity references require review.');
        }
        foreach ($connection->select("SELECT tablename FROM pg_tables WHERE schemaname='iomdms'") as $table) {
            if (! in_array($table->tablename, ['system_users', 'net_types'], true) && $connection->table('iomdms.'.$table->tablename)->exists()) {
                throw new RuntimeException('Protected profile/business records appeared before replacement.');
            }
        }
        $oldNets = $connection->table('iomdms.net_types')->orderBy('net_type_id')->get();
        foreach ($source['net_types'] as $net) {
            if ($oldNets->contains('net_type_id', $net['net_type_id']) || $oldNets->contains(static fn ($row): bool => mb_strtolower($row->type_name) === mb_strtolower($net['type_name']))) {
                throw new RuntimeException('Source/local Net Type identity or name collision; no automatic mapping.');
            }
        }
        $connection->table('public.password_reset_tokens')->whereIn('email', array_column($users, 'email'))->delete();
        if ($connection->table('iomdms.system_users')->whereIn('user_id', $this->approvedLocalIds)->delete() !== 6) {
            throw new RuntimeException('Demo deletion count mismatch; rolling back.');
        }
        foreach (['zones', 'net_types', 'system_users', 'admins', 'company_staff', 'managers', 'supervisors', 'delivery_staff', 'outside_workers', 'worker_qualifications'] as $table) {
            foreach ($source[$table] as $row) {
                $connection->table('iomdms.'.$table)->insert($row);
            }
        }
        foreach (['manager' => 'MGR', 'supervisor' => 'SP', 'worker' => 'OW', 'driver' => 'DS'] as $kind => $prefix) {
            $highest = 0;
            foreach ($source['company_staff'] as $staff) {
                if (preg_match('/\A'.$prefix.'([0-9]+)\z/D', $staff['employee_code'], $matches) === 1) {
                    $highest = max($highest, (int) $matches[1]);
                }
            }
            $sequence = 'iomdms.'.$kind.'_employee_code_seq';
            $state = $connection->selectOne('SELECT last_value,is_called FROM '.$sequence);
            $next = (int) $state->last_value + ($state->is_called ? 1 : 0);
            if ($next <= $highest) {
                $connection->getPdo()->exec('ALTER SEQUENCE '.$sequence.' RESTART WITH '.($highest + 1));
            }
        }
        foreach (['system_users' => 15, 'company_staff' => 14, 'outside_workers' => 9, 'worker_qualifications' => 18, 'zones' => 2, 'net_types' => 8] as $table => $count) {
            if ($connection->table('iomdms.'.$table)->count() !== $count) {
                throw new RuntimeException('Post-import count mismatch: '.$table);
            }
        }
        if ($connection->table('iomdms.net_types')->whereIn('net_type_id', $oldNets->pluck('net_type_id'))->orderBy('net_type_id')->get()->toJson() !== $oldNets->toJson()) {
            throw new RuntimeException('Original Net Types changed; rolling back.');
        }
        foreach (['system_users' => 'user_id', 'company_staff' => 'user_id', 'admins' => 'user_id', 'managers' => 'user_id', 'supervisors' => 'user_id',
            'outside_workers' => 'user_id', 'delivery_staff' => 'user_id', 'worker_qualifications' => 'qualification_id'] as $table => $key) {
            foreach ($source[$table] as $row) {
                $actual = (array) $connection->table('iomdms.'.$table)->where($key, $row[$key])->first();
                foreach ($row as $column => $value) {
                    if (($actual[$column] ?? null) !== $value) {
                        throw new RuntimeException('Imported field mismatch: '.$table.'.'.$column);
                    }
                }
            }
        }
        foreach ($connection->select("SELECT tablename FROM pg_tables WHERE schemaname='iomdms'") as $table) {
            if (! in_array($table->tablename, ['system_users', 'net_types', 'zones', 'admins', 'company_staff', 'managers', 'supervisors', 'delivery_staff', 'outside_workers', 'worker_qualifications'], true)
                && $connection->table('iomdms.'.$table->tablename)->exists()) {
                throw new RuntimeException('Unexpected transactional data after import.');
            }
        }
    }
}
