<?php

namespace App\Console\Commands;

use App\Actions\IomdmsDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class IomdmsDatabaseCommand extends Command
{
    protected $signature = 'iomdms:database {--database= : Exact target PostgreSQL database name} {--upgrade : Apply versioned migrations to an existing SQL-first database} {--authorize-demo-upgrade : Explicitly authorize an existing local iomdms_vismal_demo upgrade only} {--backfill= : Reviewed legacy identity backfill JSON file}';

    protected $description = 'Initialize or upgrade an explicitly named isolated integration database without resetting data';

    public function handle(): int
    {
        $original = DB::getDefaultConnection();
        $originalDemoAuthorization = config('iomdms.authorized_demo_upgrade');
        try {
            $target = (string) $this->option('database');
            $authorizeDemo = (bool) $this->option('authorize-demo-upgrade');
            if ($authorizeDemo && ! $this->option('upgrade')) {
                throw new RuntimeException('Demo authorization requires --upgrade; initialization remains forbidden.');
            }
            IomdmsDatabase::assertUpgradeTarget($target, $authorizeDemo);
            $settings = config('database.connections.pgsql');
            if (! is_array($settings)) {
                throw new RuntimeException('A PostgreSQL connection must be configured.');
            }
            $neonEnvironment = $this->option('env') === 'neon.local' || $this->laravel->environmentFile() === '.env.neon.local';
            if ($neonEnvironment && ($this->laravel->configurationIsCached() || $this->laravel->environmentFile() !== '.env.neon.local')) {
                throw new RuntimeException('Select --env=neon.local with uncached configuration before initializing Neon.');
            }
            config(['database.connections.iomdms_install' => IomdmsDatabase::connectionSettings($settings, $target, $neonEnvironment)]);
            DB::setDefaultConnection('iomdms_install');
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql' || $connection->scalar('SELECT current_database()') !== $target) {
                throw new RuntimeException('The connected database does not match the requested target.');
            }
            config(['iomdms.authorized_demo_upgrade' => $authorizeDemo]);
            if ($authorizeDemo) {
                IomdmsDatabase::assertIdentityMigrationTarget($connection);
            }
            $this->info('Connected database: '.$target);
            $path = $this->option('backfill');
            if (is_string($path) && $path !== '') {
                $contents = is_file($path) ? file_get_contents($path) : false;
                if ($contents === false) {
                    throw new RuntimeException('The reviewed backfill file cannot be read.');
                }
                config(['iomdms.identity_backfill' => json_decode($contents, true, 512, JSON_THROW_ON_ERROR)]);
            }
            if (! $this->option('upgrade')) {
                IomdmsDatabase::initialize($connection);
            } elseif (! $connection->getSchemaBuilder()->hasTable('iomdms.system_users')) {
                throw new RuntimeException('Upgrade requires an existing SQL-first domain schema.');
            }

            return $this->call('migrate', [
                '--database' => 'iomdms_install', '--path' => IomdmsDatabase::migrations(), '--force' => true,
            ]);
        } catch (Throwable $exception) {
            $this->error($exception instanceof QueryException
                ? 'Database operation failed with SQLSTATE '.$exception->getCode().'. No destructive reset was attempted.'
                : ($exception instanceof RuntimeException && ! $exception instanceof \PDOException
                    ? $exception->getMessage() : 'Database initialization failed. Connection details are withheld.'));

            return self::FAILURE;
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('iomdms_install');
            config(['iomdms.identity_backfill' => null]);
            config(['iomdms.authorized_demo_upgrade' => $originalDemoAuthorization]);
        }
    }
}
