<?php

namespace App\Actions;

use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Database\Connection;
use RuntimeException;

class IomdmsDatabase
{
    /**
     * Resolve a URL before selecting an installation connection; never inherit
     * localhost defaults from an incomplete explicitly selected Neon environment.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function connectionSettings(array $settings, string $target, bool $requireNeon = false): array
    {
        $url = $settings['url'] ?? null;
        $components = null;
        if ($url !== null && $url !== '') {
            if (! is_string($url)) {
                throw new RuntimeException('The PostgreSQL connection URL is invalid.');
            }
            $components = parse_url($url);
            if (! is_array($components) || ! in_array($components['scheme'] ?? null, ['postgres', 'postgresql', 'pgsql'], true)
                || empty($components['host']) || empty($components['user']) || empty($components['path']) || $components['path'] === '/') {
                throw new RuntimeException('The PostgreSQL URL must identify its host, database and user.');
            }
        }
        try {
            $resolved = (new ConfigurationUrlParser)->parseConfiguration($settings);
        } catch (\Throwable) {
            throw new RuntimeException('The PostgreSQL connection URL could not be resolved.');
        }
        if (($resolved['driver'] ?? null) !== 'pgsql' || ! is_string($resolved['host'] ?? null) || $resolved['host'] === '') {
            throw new RuntimeException('An explicit PostgreSQL connection is required.');
        }
        if (is_array($components) && ($resolved['host'] !== rawurldecode($components['host'])
            || ($resolved['database'] ?? null) !== rawurldecode(substr($components['path'], 1))
            || $resolved['database'] !== $target)) {
            throw new RuntimeException('The connection URL and explicitly requested database must match.');
        }
        $neon = preg_match('/\A[a-z0-9.-]+\.neon\.tech\z/iD', $resolved['host']) === 1;
        if ($requireNeon && ! $neon) {
            throw new RuntimeException('The selected Neon environment must identify a Neon host; local fallback is forbidden.');
        }
        if ($neon) {
            if (is_array($components) && (! isset($components['pass']) || rawurldecode($components['pass']) === '')) {
                throw new RuntimeException('A Neon URL must supply its own credentials; local credential fallback is forbidden.');
            }
            if (($resolved['database'] ?? null) !== $target || empty($resolved['username']) || empty($resolved['password'])) {
                throw new RuntimeException('The Neon connection must contain the requested database and complete credentials.');
            }
            if (is_array($components)) {
                $resolved['port'] = $components['port'] ?? 5432;
            }
            $resolved['sslmode'] = 'verify-full';
            $resolved['sslrootcert'] = $settings['sslrootcert'] ?? $resolved['sslrootcert']
                ?? (ini_get('openssl.cafile') ?: (ini_get('curl.cainfo') ?: 'system'));
            unset($resolved['server_options'], $resolved['connect_via_database'], $resolved['connect_via_port']);
        }

        return array_replace($resolved, ['url' => null, 'database' => $target]);
    }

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
            'database/migrations/2026_12_20_080000_add_status_to_worker_qualifications_table.php',
            'database/migrations/2026_12_20_090000_add_planned_net_type_to_stocks_table.php',
            'database/migrations/2026_12_20_105451_enforce_stock_assignment_lifecycle.php',
            'database/migrations/2026_12_21_064745_replace_rejected_route_status_with_cancelled.php',
            'database/migrations/2026_12_21_091306_simplify_route_optimization_status.php',
            'database/migrations/2026_12_23_034059_add_receiver_verification_to_stock_handovers.php',
            'database/migrations/2026_12_25_000000_extend_net_manufacturing_workflow.php',
            'database/migrations/2026_12_25_000001_extend_net_discrepancy_provenance.php',
            'database/migrations/2026_12_25_000002_create_stock_item_sections.php',
            'database/migrations/2026_12_25_000003_enforce_sequential_net_stages.php',
            'database/migrations/2026_12_26_000000_protect_receiver_verified_worker_collections.php',
            'database/migrations/2026_12_26_000001_protect_receiver_verified_company_returns.php',
            'database/migrations/2026_12_28_142728_remove_zone_delivery_day_for_monday_deliveries.php',
            'database/migrations/2026_12_28_153203_convert_availability_requests_to_capacity_percentages.php',
            'database/migrations/2026_12_30_000000_add_review_tracking_to_availability_requests.php',
            'database/migrations/2026_12_30_000001_allow_cancelled_capacity_requests.php',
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
        $schema = file_get_contents(database_path('sql/IOMDMS_bootstrap_schema_v1.sql'));
        if ($schema === false) {
            throw new RuntimeException('The versioned historical bootstrap schema is missing.');
        }
        $connection->getPdo()->exec($schema);
    }

    public static function assertUpgradeTarget(string $database, bool $authorizeDemo = false): void
    {
        if (! $authorizeDemo) {
            self::assertTarget($database);

            return;
        }
        if ($database !== 'iomdms_vismal_demo' || ! app()->runningInConsole() || ! app()->environment('local')) {
            throw new RuntimeException('Demo authorization requires a local console upgrade of iomdms_vismal_demo only.');
        }
    }

    public static function assertIdentityMigrationTarget(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Identity migration requires PostgreSQL.');
        }
        $database = $connection->scalar('SELECT current_database()');
        if ($database === 'iomdms') {
            if (UpgradeLegacyLocalIomdms::authorized($connection)) {
                return;
            }
            if (config('iomdms.local_rebuild_connection') === $connection && $connection->transactionLevel() > 0) {
                RebuildLocalIomdms::assertConnection($connection);

                return;
            }
            throw new RuntimeException('Identity migration cannot alter the preserved development database.');
        }
        if ($database === 'iomdms_vismal_demo') {
            self::assertUpgradeTarget($database, config('iomdms.authorized_demo_upgrade') === true);
            if ($connection->getDatabaseName() !== $database
                || $connection->getConfig('host') !== '127.0.0.1'
                || (string) $connection->getConfig('port') !== '5432'
                || $connection->scalar('SELECT host(inet_server_addr())') !== '127.0.0.1') {
                throw new RuntimeException('Authorized demo upgrade requires the verified loopback PostgreSQL connection.');
            }
        }
    }
}
