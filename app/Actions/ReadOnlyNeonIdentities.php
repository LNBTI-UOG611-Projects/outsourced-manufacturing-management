<?php

namespace App\Actions;

use PDO;
use RuntimeException;
use Throwable;

final class ReadOnlyNeonIdentities
{
    /** @param array<string, mixed> $settings
     * @return array<string, list<array<string, mixed>>>
     */
    public function read(array $settings): array
    {
        $config = IomdmsDatabase::connectionSettings($settings, 'iomdms_shared', true);
        $dsn = 'pgsql:host='.$config['host'].';port='.$config['port'].';dbname=iomdms_shared;sslmode=verify-full;connect_timeout=5;sslrootcert='.$config['sslrootcert'];
        // A fresh connection and emulated prepares avoid pooled prepared-statement reuse.
        $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
        try {
            $pdo->beginTransaction();
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $pdo->exec("SET LOCAL TIME ZONE 'UTC'");
            $pdo->exec("SET LOCAL statement_timeout = '5s'");
            $identity = $this->rows($pdo, "SELECT current_database() AS database, current_setting('transaction_read_only') AS mode")[0] ?? [];
            if (($identity['database'] ?? null) !== 'iomdms_shared' || ($identity['mode'] ?? null) !== 'on') {
                throw new RuntimeException('The source must be the shared database in a read-only transaction.');
            }
            $result = [];
            foreach (['system_users', 'admins', 'company_staff', 'managers', 'supervisors', 'delivery_staff', 'outside_workers', 'worker_qualifications', 'net_types', 'zones'] as $table) {
                $result[$table] = $this->rows($pdo, 'SELECT * FROM iomdms.'.$table);
            }

            return $result;
        } catch (Throwable) {
            throw new RuntimeException('Read-only source snapshot failed; no import was attempted.');
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            throw new RuntimeException('Source query failed.');
        }
        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
