<?php

namespace App\Actions;

use Illuminate\Database\Connection;
use RuntimeException;

class IomdmsDatabase
{
    /** @return list<string> */
    public static function migrations(): array
    {
        return [
            'database/migrations/2026_11_17_135029_add_fortify_columns_to_system_users_table.php',
            'database/migrations/2026_11_17_164143_create_password_reset_tokens_table.php',
            'database/migrations/2026_12_04_000000_add_status_to_net_types_table.php',
            'database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php',
            'database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php',
            'database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php',
            'database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php',
            'database/migrations/2026_12_19_050618_upgrade_identity_to_shared_foundation.php',
            'database/migrations/2026_12_19_220000_finalize_supervisor_zone_assignment_lifecycle.php',
            'database/migrations/2026_12_20_070000_restore_scheduled_supervisor_renewals.php',
        ];
    }

    public static function assertTarget(string $database): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_]{0,62}\z/D', $database)
            || in_array($database, ['iomdms', 'iomdms_test', 'iomdms_vismal_demo', 'postgres', 'template0', 'template1'], true)) {
            throw new RuntimeException('Choose an explicitly named new integration database; preserved and test databases are forbidden.');
        }
    }

    public static function initialize(Connection $connection): void
    {
        self::assertTarget($connection->getDatabaseName());
        if ($connection->getDriverName() !== 'pgsql'
            || $connection->scalar('SELECT current_database()') !== $connection->getDatabaseName()) {
            throw new RuntimeException('The live PostgreSQL database does not match the requested initialization target.');
        }
        if ((int) $connection->scalar("SELECT count(*) FROM information_schema.tables WHERE table_schema NOT IN ('pg_catalog', 'information_schema') AND table_type = 'BASE TABLE'") !== 0
            || (int) $connection->scalar("SELECT count(*) FROM information_schema.sequences WHERE sequence_schema NOT IN ('pg_catalog', 'information_schema')") !== 0) {
            throw new RuntimeException('Initialization requires an empty database. Use the explicit upgrade mode for an existing SQL-first database.');
        }
        $schema = file_get_contents(database_path('sql/IOMDMS_confirmed_schema.sql'));
        if ($schema === false) {
            throw new RuntimeException('The versioned confirmed domain schema is missing.');
        }
        $connection->getPdo()->exec($schema);
    }
}
