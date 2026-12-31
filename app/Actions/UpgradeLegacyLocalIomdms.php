<?php

namespace App\Actions;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use RuntimeException;
use Symfony\Component\Process\Process;

final class UpgradeLegacyLocalIomdms
{
    private static ?Connection $authorized = null;

    /**
     * Review source links independently of names. Exact UUID, email and role
     * agreement is required; different identities require a separate reviewed plan.
     *
     * @param  list<array<string, mixed>>  $local
     * @param  list<array<string, mixed>>  $source
     * @return array<string, mixed>
     */
    public static function identityPlan(array $local, array $source): array
    {
        $users = [];
        foreach ($local as $user) {
            $matches = array_values(array_filter($source, static fn (array $candidate): bool => $candidate['user_id'] === $user['user_id']
                && strcasecmp($candidate['email'], $user['email']) === 0 && $candidate['role'] === $user['role']));
            if (count($matches) !== 1) {
                throw new RuntimeException('Unresolved legacy identity: '.$user['user_id'].'. No unique UUID/email/role source agreement.');
            }
            $match = $matches[0];
            if ($match['account_status'] !== $user['account_status'] || $match['password_hash'] !== $user['password_hash']) {
                throw new RuntimeException('Source credentials or activation differ for '.$user['user_id'].'; preserve and review independently.');
            }
            $users[$user['user_id']] = ['account_status' => $user['account_status'], 'password_set_at' => $match['password_set_at']];
        }

        return ['users' => $users, 'staff' => [], 'drivers' => []];
    }

    public static function authorized(Connection $connection): bool
    {
        if (self::$authorized !== $connection) {
            return false;
        }
        self::assertLocal($connection);
        if ($connection->transactionLevel() < 1) {
            throw new RuntimeException('The preservation transaction is required.');
        }

        return true;
    }

    private static function assertLocal(Connection $connection): void
    {
        $config = $connection->getConfig();
        if (! app()->runningInConsole() || ! app()->environment('local') || app()->configurationIsCached()
            || $connection->getDriverName() !== 'pgsql' || $config['host'] !== '127.0.0.1'
            || (string) $config['port'] !== '5432' || $config['database'] !== 'iomdms'
            || ! empty($config['url']) || ! empty($config['server_options'])
            || $connection->scalar('SELECT current_database()') !== 'iomdms'
            || $connection->scalar('SELECT host(inet_server_addr())') !== '127.0.0.1'
            || (int) $connection->scalar('SELECT inet_server_port()') !== 5432) {
            throw new RuntimeException('Legacy upgrade requires uncached local console 127.0.0.1:5432/iomdms.');
        }
    }

    /**
     * This first compatibility path is deliberately limited to the legacy
     * accounts/catalog-only installation. Populated role/business tables stop it.
     * Source snapshot remains in memory; credentials must never be logged.
     *
     * @param  array<string, list<array<string, mixed>>>  $source
     */
    public function run(Connection $connection, string $backup, string $restoreBinary, array $source, ?ReplaceLocalDemoIdentities $replacement = null): void
    {
        self::assertLocal($connection);
        if ($connection->transactionLevel() !== 0 || self::$authorized !== null || ! is_readable($backup)) {
            throw new RuntimeException('A fresh session and readable backup are required.');
        }
        $manifest = json_decode((string) file_get_contents($backup.'.json'), true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['database'] ?? null) !== 'iomdms' || ($manifest['host'] ?? null) !== '127.0.0.1'
            || ($manifest['port'] ?? null) !== 5432 || ($manifest['sha256'] ?? null) !== hash_file('sha256', $backup)) {
            throw new RuntimeException('Backup checksum and exact local identity must match.');
        }
        $listing = new Process([$restoreBinary, '--list', $backup]);
        $listing->setTimeout(60)->mustRun();
        if (! str_contains($listing->getOutput(), 'TABLE DATA iomdms system_users') || ! str_contains($listing->getOutput(), 'TABLE DATA public migrations')) {
            throw new RuntimeException('Backup is missing identity or migration history.');
        }
        (new Process([$restoreBinary, '--file='.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $backup]))->setTimeout(60)->mustRun();
        $original = config('iomdms.identity_backfill');
        try {
            $connection->transaction(function () use ($connection, $source, $manifest, $replacement): void {
                $connection->statement("SET LOCAL lock_timeout = '5s'");
                $connection->statement("SET LOCAL TIME ZONE 'UTC'");
                $connection->select('SELECT pg_advisory_xact_lock(?)', [81219001]);
                foreach ($connection->select("SELECT tablename FROM pg_tables WHERE schemaname='iomdms' ORDER BY tablename") as $table) {
                    $name = $table->tablename;
                    if (preg_match('/\A[a-z_]+\z/D', $name) !== 1) {
                        throw new RuntimeException('Unexpected table name.');
                    }
                    $connection->getPdo()->exec('LOCK TABLE iomdms.'.$name.' IN ACCESS EXCLUSIVE MODE');
                    if (! in_array($name, ['system_users', 'net_types'], true) && $connection->table('iomdms.'.$name)->exists()) {
                        throw new RuntimeException('Populated role/business tables need an extended preservation plan.');
                    }
                }
                $users = array_values($connection->table('iomdms.system_users')->orderBy('user_id')->get()->map(static fn ($row): array => (array) $row)->all());
                $nets = $connection->table('iomdms.net_types')->orderBy('net_type_id')->get()->toJson();
                if (($manifest['users_sha256'] ?? null) !== hash('sha256', json_encode($users, JSON_THROW_ON_ERROR))
                    || ($manifest['net_types_sha256'] ?? null) !== hash('sha256', $nets)) {
                    throw new RuntimeException('Existing accounts/catalog changed since the reviewed backup.');
                }
                config(['iomdms.identity_backfill' => $replacement === null
                    ? self::identityPlan($users, $source['system_users'])
                    : $replacement->upgradePlan($users, $source)]);
                self::$authorized = $connection;
                try {
                    if (app(Kernel::class)->call('migrate', ['--database' => $connection->getName(), '--path' => IomdmsDatabase::migrations(), '--force' => true, '--no-interaction' => true]) !== 0) {
                        throw new RuntimeException('Migration failed; all transactional changes must roll back.');
                    }
                    foreach ($users as $before) {
                        $after = (array) $connection->table('iomdms.system_users')->where('user_id', $before['user_id'])->first();
                        foreach ($before as $column => $value) {
                            if ($column === 'email_verified_at') {
                                $converted = $after[$column] ?? null;
                                if (($value === null) !== ($converted === null)
                                    || ($value !== null && (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp()
                                        !== (new \DateTimeImmutable($converted))->getTimestamp())) {
                                    throw new RuntimeException('Email verification instant changed; rolling back.');
                                }

                                continue;
                            }
                            if (($after[$column] ?? null) !== $value) {
                                throw new RuntimeException('Existing account data changed; rolling back.');
                            }
                        }
                    }
                    if ($connection->table('iomdms.system_users')->count() !== count($users)
                        || $connection->table('iomdms.net_types')->orderBy('net_type_id')->get()->toJson() !== $nets) {
                        throw new RuntimeException('Existing accounts/catalog were not preserved.');
                    }
                    if ($replacement !== null) {
                        $replacement->replace($connection, $source);
                    }
                    $ledger = $connection->table('public.migrations')->pluck('migration')->all();
                    $expected = array_map(static fn (string $path): string => basename($path, '.php'), IomdmsDatabase::migrations());
                    sort($ledger);
                    sort($expected);
                    if ($ledger !== $expected) {
                        throw new RuntimeException('Migration ledger differs from the authoritative manifest.');
                    }
                    $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');
                } finally {
                    self::$authorized = null;
                }
            });
        } finally {
            config(['iomdms.identity_backfill' => $original]);
        }
    }
}
