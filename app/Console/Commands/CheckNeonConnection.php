<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Database\Connectors\PostgresConnector;
use PDO;
use RuntimeException;
use Throwable;

#[Signature('iomdms:neon-check')]
#[Description('Verify the explicitly selected Neon environment using TLS and a read-only transaction')]
class CheckNeonConnection extends Command
{
    public function handle(): int
    {
        if ($this->laravel->configurationIsCached() || $this->laravel->environmentFile() !== '.env.neon.local') {
            $this->error('Use php artisan iomdms:neon-check --env=neon.local with uncached configuration. The regular .env is not changed.');

            return self::FAILURE;
        }
        $pdo = null;
        try {
            $configuration = self::readOnlyConfiguration(config('database.connections.pgsql'));
            $pdo = app(PostgresConnector::class)->connect($configuration);
            $pdo->exec('BEGIN READ ONLY');
            $statement = $pdo->query("SELECT current_database() AS database_name, current_setting('search_path') AS search_path, current_setting('transaction_read_only') AS read_only, EXISTS (SELECT 1 FROM pg_namespace WHERE nspname = 'iomdms') AS domain_schema_exists");
            if ($statement === false) {
                throw new RuntimeException('Read-only query failed.');
            }
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row) || $row['read_only'] !== 'on') {
                throw new RuntimeException('Read-only verification failed.');
            }
            $pdo->rollBack();
            $this->table(['Check', 'Result'], [
                ['Remote database', $row['database_name']], ['TLS certificate/hostname verification', 'PASS'],
                ['Read-only transaction', 'PASS'], ['search_path', $row['search_path']],
                ['iomdms schema', $row['domain_schema_exists'] ? 'Present' : 'Not present (no schema created)'],
            ]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = strtolower($exception->getMessage());
            $category = str_contains($message, 'certificate') || str_contains($message, 'sslrootcert') ? 'TLS trust configuration'
                : (str_contains($message, 'password authentication') ? 'Authentication' : 'Connection or configuration');
            $this->error($category.' check failed. Connection details are withheld to protect credentials.');

            return self::FAILURE;
        }
    }

    /** @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function readOnlyConfiguration(array $configuration): array
    {
        if (! is_string($configuration['url'] ?? null) || $configuration['url'] === '') {
            throw new RuntimeException('A Neon URL is required.');
        }
        $resolved = (new ConfigurationUrlParser)->parseConfiguration($configuration);
        if (($resolved['driver'] ?? null) !== 'pgsql' || ! preg_match('/\A[a-z0-9.-]+\.neon\.tech\z/iD', $resolved['host'] ?? '')
            || empty($resolved['database'])) {
            throw new RuntimeException('Only an explicit remote Neon PostgreSQL connection is permitted.');
        }
        $resolved['url'] = null;
        $resolved['sslmode'] = 'verify-full';
        $resolved['sslrootcert'] = $configuration['sslrootcert'] ?? (ini_get('openssl.cafile') ?: (ini_get('curl.cainfo') ?: 'system'));
        $resolved['options'] = [PDO::ATTR_TIMEOUT => 10];
        unset($resolved['server_options'], $resolved['connect_via_database'], $resolved['connect_via_port']);

        return $resolved;
    }
}
