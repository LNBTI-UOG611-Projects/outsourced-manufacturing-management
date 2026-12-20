<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

test('the index arbitrates a competing creation or replacement after cancellation', function (bool $replacement) {
    if (! extension_loaded('pgsql')) {
        $this->markTestSkipped('The native pgsql extension is required for asynchronous PostgreSQL queries.');
    }

    $config = DB::connection()->getConfig();
    $parameters = [
        'host' => $config['host'], 'port' => $config['port'], 'dbname' => 'iomdms_test',
        'user' => $config['username'], 'password' => $config['password'], 'sslmode' => $config['sslmode'], 'connect_timeout' => 5,
    ];
    $connectionString = collect($parameters)
        ->map(fn ($value, string $key) => $key."='".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value)."'")
        ->implode(' ');
    $connect = static function () use ($connectionString): Connection {
        $connection = @pg_connect($connectionString, PGSQL_CONNECT_FORCE_NEW);
        if (! $connection || pg_fetch_result(pg_query($connection, 'SELECT current_database()'), 0, 0) !== 'iomdms_test') {
            throw new RuntimeException('Concurrent Stock writes require a verified iomdms_test connection.');
        }

        return $connection;
    };

    $writer = $connect();
    $contender = $connect();
    $zone = (string) Str::uuid();
    $worker = (string) Str::uuid();
    $insertStock = "INSERT INTO iomdms.stocks (outside_worker_id, week_start_date, planned_quantity, status) VALUES ($1, '2026-12-07', 5, 'planned')";
    $fixtureCommitted = false;
    $writerOpen = false;
    $pending = false;

    try {
        pg_query($writer, 'BEGIN');
        $writerOpen = true;
        pg_query_params($writer, "INSERT INTO iomdms.zones (zone_id, zone_name, delivery_day) VALUES ($1, 'Concurrency fixture', 1)", [$zone]);
        pg_query_params($writer, "INSERT INTO iomdms.system_users (user_id, name, role, email, password_hash, account_status) VALUES ($1, 'Concurrent Worker', 'outside_worker', $2, 'unused fixture', 'active')", [$worker, $worker.'@example.test']);
        pg_query_params($writer, "INSERT INTO iomdms.company_staff (user_id, employee_code, onboarding_status, onboarding_completed_at) VALUES ($1, $2, 'completed', CURRENT_TIMESTAMP)", [$worker, 'T-'.$worker]);
        pg_query_params($writer, "INSERT INTO iomdms.outside_workers (user_id, zone_id, address) VALUES ($1, $2, 'Fixture address')", [$worker, $zone]);
        if ($replacement) {
            pg_query_params($writer, $insertStock, [$worker]);
        }
        pg_query($writer, 'COMMIT');
        $writerOpen = false;
        $fixtureCommitted = true;

        pg_query($writer, 'BEGIN');
        $writerOpen = true;
        if ($replacement) {
            pg_query_params($writer, "UPDATE iomdms.stocks SET status = 'cancelled' WHERE outside_worker_id = $1", [$worker]);
        } else {
            pg_query_params($writer, $insertStock, [$worker]);
        }

        pg_query($contender, 'BEGIN');
        pg_query($contender, "SET LOCAL statement_timeout = '10s'");
        $pending = pg_send_query_params($contender, $insertStock, [$worker]);
        expect($pending)->toBeTrue();

        $deadline = microtime(true) + 5;
        do {
            $blocking = pg_query_params($writer, 'SELECT $1::integer = ANY(pg_blocking_pids($2::integer))', [pg_get_pid($writer), pg_get_pid($contender)]);
            $waiting = pg_fetch_result($blocking, 0, 0) === 't';
            if (! $waiting) {
                usleep(10000);
            }
        } while (! $waiting && microtime(true) < $deadline);
        expect($waiting)->toBeTrue();

        pg_query($writer, 'COMMIT');
        $writerOpen = false;
        $result = pg_get_result($contender);
        expect($result)->toBeInstanceOf(Result::class);
        expect(pg_get_result($contender))->toBeFalse();
        $pending = false;

        if ($replacement) {
            expect(pg_result_status($result))->toBe(PGSQL_COMMAND_OK);
            $rows = pg_query_params($contender, 'SELECT status FROM iomdms.stocks WHERE outside_worker_id = $1 ORDER BY status', [$worker]);
            expect(pg_fetch_all_columns($rows))->toBe(['cancelled', 'planned']);
        } else {
            expect(pg_result_error_field($result, PGSQL_DIAG_SQLSTATE))->toBe('23505')
                ->and(pg_result_error_field($result, PGSQL_DIAG_CONSTRAINT_NAME))->toBe('uq_stocks_worker_week_active');
            $count = pg_query_params($writer, 'SELECT count(*) FROM iomdms.stocks WHERE outside_worker_id = $1', [$worker]);
            expect(pg_fetch_result($count, 0, 0))->toBe('1');
        }
    } finally {
        if ($writerOpen) {
            pg_query($writer, 'ROLLBACK');
        }
        if ($pending) {
            while (pg_get_result($contender) !== false) {
                // Drain the asynchronous results before issuing another command.
            }
        }
        pg_query($contender, 'ROLLBACK');
        if ($fixtureCommitted) {
            pg_query_params($writer, 'DELETE FROM iomdms.stocks WHERE outside_worker_id = $1', [$worker]);
            pg_query_params($writer, 'DELETE FROM iomdms.system_users WHERE user_id = $1', [$worker]);
            pg_query_params($writer, 'DELETE FROM iomdms.zones WHERE zone_id = $1', [$zone]);
        }
        pg_close($contender);
        pg_close($writer);
    }
})->with(['competing inserts' => false, 'replacement waits for cancellation' => true]);
