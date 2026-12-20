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
