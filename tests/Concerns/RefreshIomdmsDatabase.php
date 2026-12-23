<?php

namespace Tests\Concerns;

use App\Actions\IomdmsDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait RefreshIomdmsDatabase
{
    use RefreshDatabase;

    protected function migrateDatabases(): void
    {
        $connection = DB::connection();
        $existingSchema = config('database.testing_existing_schema') === true;
        if ($existingSchema && ($connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '5432')) {
            throw new RuntimeException('Transaction-only tests require the verified loopback iomdms_test connection.');
        }

        if (
            ! app()->environment('testing') ||
            $connection->getDriverName() !== 'pgsql' ||
            $connection->getDatabaseName() !== 'iomdms_test' ||
            $connection->scalar('SELECT current_database()') !== 'iomdms_test'
        ) {
            throw new RuntimeException(
                'Database reset requires the PostgreSQL iomdms_test database in the testing environment.'
            );
        }

        if ($existingSchema) {
            if ($connection->scalar('SELECT host(inet_server_addr())') !== '127.0.0.1'
                || (int) $connection->scalar('SELECT inet_server_port()') !== 5432) {
                throw new RuntimeException('Transaction-only tests require the verified loopback iomdms_test connection.');
            }
            $required = array_map(static fn (string $path): string => basename($path, '.php'), IomdmsDatabase::migrations());
            $applied = $connection->table('public.migrations')->pluck('migration')->all();
            if (array_diff($required, $applied) !== []) {
                throw new RuntimeException('Transaction-only tests require the complete current migration ledger; no automatic migration or reset is allowed.');
            }

            return;
        }

        $schema = file_get_contents(
            database_path('sql/IOMDMS_bootstrap_schema_v1.sql')
        );

        if ($schema === false) {
            throw new RuntimeException('Could not read the IOMDMS schema SQL.');
        }

        $connection->unprepared('DROP SCHEMA IF EXISTS iomdms CASCADE');
        $connection->unprepared('DROP TABLE IF EXISTS public.password_reset_tokens');
        $connection->unprepared('DROP TABLE IF EXISTS public.migrations');
        $connection->unprepared($schema);

        $this->artisan('migrate', [
            '--path' => IomdmsDatabase::migrations(),
            '--force' => true,
        ])->assertExitCode(0);

    }
}
