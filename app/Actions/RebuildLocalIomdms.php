<?php

namespace App\Actions;

use Closure;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Database\Connection;
use RuntimeException;
use stdClass;
use Symfony\Component\Process\Process;

final class RebuildLocalIomdms
{
    public static function assertConnection(Connection $connection): void
    {
        $settings = (new ConfigurationUrlParser)->parseConfiguration($connection->getConfig());
        if (! app()->runningInConsole() || ! app()->environment('local')
            || ($settings['driver'] ?? null) !== 'pgsql' || ($settings['host'] ?? null) !== '127.0.0.1'
            || (string) ($settings['port'] ?? '') !== '5432' || ($settings['database'] ?? null) !== 'iomdms'
            || ($settings['search_path'] ?? null) !== 'public'
            || ! empty($settings['connect_via_database']) || ! empty($settings['connect_via_port'])
            || ! empty($settings['server_options'])) {
            throw new RuntimeException('Rebuild requires local console configuration for exactly 127.0.0.1:5432/iomdms, search_path public.');
        }
        $identity = $connection->selectOne("SELECT current_database() AS database, host(inet_server_addr()) AS host, inet_server_port() AS port, current_setting('search_path') AS search_path");
        if ($identity === null || $identity->database !== 'iomdms' || $identity->host !== '127.0.0.1'
            || (int) $identity->port !== 5432 || $identity->search_path !== 'public') {
            throw new RuntimeException('The live local rebuild identity or schema search path does not match.');
        }
    }

    /** @param Closure(): int $migrate */
    public function run(Connection $connection, string $backup, Closure $migrate): void
    {
        self::assertConnection($connection);
        if ($connection->transactionLevel() !== 0 || $backup === '' || ! is_readable($backup)) {
            throw new RuntimeException('A readable pre-rebuild backup and a new transaction are required.');
        }
        $manifestPath = preg_replace('/\.dump$/D', '.json', $backup);
        if ($manifestPath === null || $manifestPath === $backup || ! is_readable($manifestPath)) {
            throw new RuntimeException('A matching backup manifest is required.');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($manifest) || ($manifest['identity']['database'] ?? null) !== 'iomdms'
            || ($manifest['identity']['host'] ?? null) !== '127.0.0.1' || (int) ($manifest['identity']['port'] ?? 0) !== 5432
            || ! is_array($manifest['tables'] ?? null) || count($manifest['tables']) !== 37
            || ($manifest['backup']['bytes'] ?? null) !== filesize($backup)
            || ($manifest['backup']['sha256'] ?? null) !== hash_file('sha256', $backup)) {
            throw new RuntimeException('Backup identity, checksum or inventory is incompatible.');
        }
        $list = new Process(['pg_restore', '--list', $backup]);
        $list->setTimeout(60)->mustRun();
        if (preg_match_all('/^\d+;.* TABLE DATA /m', $list->getOutput()) !== 37) {
            throw new RuntimeException('Backup table inventory is incomplete.');
        }
        (new Process(['pg_restore', '--file='.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), '--no-owner', '--no-acl', $backup]))
            ->setTimeout(60)->mustRun();
        $bootstrap = file_get_contents(database_path('sql/IOMDMS_bootstrap_schema_v1.sql'));
        if ($bootstrap === false || substr_count($bootstrap, 'BEGIN;') !== 1 || substr_count($bootstrap, 'COMMIT;') !== 1) {
            throw new RuntimeException('Historical bootstrap transaction boundaries require review.');
        }
        $bootstrap = str_replace(['BEGIN;', 'COMMIT;'], '', $bootstrap);
        $original = config('iomdms.local_rebuild_connection');
        try {
            $connection->transaction(function () use ($connection, $manifest, $bootstrap, $migrate): void {
                self::assertConnection($connection);
                $connection->statement("SET LOCAL lock_timeout = '5s'");
                $connection->statement("SET LOCAL statement_timeout = '60s'");
                if ((int) $connection->scalar("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND backend_type = 'client backend'") !== 0) {
                    throw new RuntimeException('Other applications are connected; stop them before rebuilding.');
                }
                $public = $connection->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename");
                if (array_map(static fn (stdClass $row): string => $row->tablename, $public) !== ['migrations', 'password_reset_tokens']) {
                    throw new RuntimeException('Unexpected public tables; ownership and scope require review.');
                }
                $known = array_map(static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME), IomdmsDatabase::migrations());
                foreach ($connection->table('public.migrations')->pluck('migration') as $migration) {
                    if (! in_array($migration, $known, true)) {
                        throw new RuntimeException('The migration ledger contains another application or unknown history.');
                    }
                }
                $tables = $connection->select("SELECT schemaname || '.' || tablename AS name FROM pg_tables WHERE schemaname IN ('iomdms', 'public') ORDER BY name");
                $names = array_map(static fn (stdClass $row): string => $row->name, $tables);
                $expectedNames = array_keys($manifest['tables']);
                sort($expectedNames);
                if ($names !== $expectedNames || array_filter($names, static fn (string $name): bool => preg_match('/\A(?:iomdms|public)\.[a-z_]+\z/D', $name) !== 1) !== []) {
                    throw new RuntimeException('Application table inventory differs from the verified backup.');
                }
                $connection->statement('LOCK TABLE '.implode(', ', $names).' IN ACCESS EXCLUSIVE MODE NOWAIT');
                foreach ($manifest['tables'] as $table => $expected) {
                    $current = $connection->selectOne("SELECT count(*) AS rows, md5(coalesce(string_agg(row_data, E'\\n' ORDER BY row_data), '')) AS fingerprint FROM (SELECT to_jsonb(t)::text AS row_data FROM {$table} t) s");
                    if ((array) $current != $expected) {
                        throw new RuntimeException('Application data changed since the backup; create a fresh verified backup.');
                    }
                }
                $external = $connection->scalar(<<<'SQL'
                    SELECT count(*) FROM pg_depend d
                    CROSS JOIN LATERAL pg_identify_object(d.refclassid, d.refobjid, d.refobjsubid) referenced
                    CROSS JOIN LATERAL pg_identify_object(d.classid, d.objid, d.objsubid) dependent
                    WHERE referenced.schema = 'iomdms' AND dependent.schema IS NOT NULL
                        AND dependent.schema NOT IN ('iomdms', 'pg_toast') AND d.deptype = 'n'
                    SQL);
                $externalKeys = $connection->scalar("SELECT count(*) FROM pg_constraint c JOIN pg_class child ON child.oid=c.conrelid JOIN pg_class parent ON parent.oid=c.confrelid WHERE c.contype='f' AND parent.relnamespace='iomdms'::regnamespace AND child.relnamespace<>'iomdms'::regnamespace");
                if ((int) $external !== 0 || (int) $externalKeys !== 0) {
                    throw new RuntimeException('Objects outside iomdms depend on its schema; no reset performed.');
                }
                config(['iomdms.local_rebuild_connection' => $connection]);
                $connection->unprepared('DROP SCHEMA iomdms CASCADE; DROP TABLE public.password_reset_tokens; DROP TABLE public.migrations;');
                if ($connection->getPdo()->exec($bootstrap) === false) {
                    throw new RuntimeException('Historical bootstrap failed; local rebuild must roll back.');
                }
                $connection->statement('SET LOCAL search_path TO public');
                if ($migrate() !== 0 || $connection->transactionLevel() !== 1) {
                    throw new RuntimeException('Migration chain failed; local rebuild must roll back.');
                }
                $ledger = $connection->table('public.migrations')->orderBy('migration')->pluck('migration')->all();
                sort($known);
                if ($ledger !== $known) {
                    throw new RuntimeException('The completed migration ledger does not match the full manifest.');
                }
                foreach ($connection->select("SELECT tablename FROM pg_tables WHERE schemaname='iomdms'") as $table) {
                    if ((int) $connection->scalar('SELECT count(*) FROM iomdms.'.$table->tablename) !== 0) {
                        throw new RuntimeException('Fresh application tables must be empty.');
                    }
                }
                if ((int) $connection->scalar("SELECT count(*) FROM pg_tables WHERE schemaname='iomdms'") !== 36
                    || (int) $connection->scalar("SELECT count(*) FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid WHERE c.relnamespace='iomdms'::regnamespace AND t.tgenabled NOT IN ('O','A')") !== 0
                    || ! $connection->scalar("SELECT EXISTS(SELECT 1 FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace WHERE e.extname='btree_gist' AND n.nspname='public')")) {
                    throw new RuntimeException('Fresh schema, trigger or extension verification failed.');
                }
            });
        } finally {
            config(['iomdms.local_rebuild_connection' => $original]);
        }
    }
}
