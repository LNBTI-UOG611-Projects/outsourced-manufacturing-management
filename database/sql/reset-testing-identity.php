<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$target = $argv[1] ?? '';
$password = getenv('IOMDMS_BASELINE_ADMIN_PASSWORD');
if (! in_array($target, ['iomdms_test', 'iomdms_vismal_demo'], true)
    || ($argv[2] ?? '') !== '--reset-confirmed'
    || $password === false || $password === '') {
    throw new RuntimeException('Provide an approved database, --reset-confirmed and IOMDMS_BASELINE_ADMIN_PASSWORD.');
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error instanceof QueryException
        ? 'Database statement failed with SQLSTATE '.$error->getCode().PHP_EOL
        : $error->getMessage().PHP_EOL);
    exit(1);
});

$settings = config('database.connections.pgsql');
config(['database.connections.identity_baseline' => array_replace($settings, [
    'url' => null, 'host' => '127.0.0.1', 'port' => 5432, 'database' => $target,
])]);

$database = DB::connection('identity_baseline');
$assertTarget = static function (Connection $connection) use ($target): void {
    if ($connection->getDriverName() !== 'pgsql'
        || $connection->scalar('SELECT current_database()') !== $target
        || $connection->scalar('SELECT host(inet_server_addr())') !== '127.0.0.1'
        || (int) $connection->scalar('SELECT inet_server_port()') !== 5432) {
        throw new RuntimeException('Connected database does not match the authorized local target.');
    }
};

$database->transaction(function () use ($database, $assertTarget, $password): void {
    $assertTarget($database);
    $database->statement("SET LOCAL lock_timeout = '5s'");
    $domainSchema = file_get_contents(__DIR__.'/IOMDMS_bootstrap_schema_v1.sql');
    $identitySchema = file_get_contents(__DIR__.'/testing_identity_v1.sql');
    if ($domainSchema === false || $identitySchema === false) {
        throw new RuntimeException('The SQL baseline files are required.');
    }

    preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m', $domainSchema, $matches);
    $expected = $matches[1];
    sort($expected);
    $domain = $database->table('information_schema.tables')->where('table_schema', 'iomdms')
        ->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
    if ($domain !== $expected) {
        throw new RuntimeException('Unexpected domain tables. Review the database before resetting.');
    }

    $runtimeTables = ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
    $public = $database->table('information_schema.tables')->where('table_schema', 'public')
        ->where('table_type', 'BASE TABLE')->pluck('table_name')->all();
    if (array_diff($public, [...$runtimeTables, 'migrations']) !== []) {
        throw new RuntimeException('Unknown public tables. Review the database before resetting.');
    }

    $tables = array_map(static fn (string $table): string => 'iomdms."'.$table.'"', $domain);
    foreach (array_intersect($public, $runtimeTables) as $table) {
        $tables[] = 'public."'.$table.'"';
    }
    $assertTarget($database);
    $database->statement('TRUNCATE TABLE '.implode(', ', $tables).' RESTART IDENTITY RESTRICT');

    if ($database->getSchemaBuilder()->hasColumn('iomdms.company_staff', 'status')) {
        $assertTarget($database);
        $database->getPdo()->exec($identitySchema);
    }

    foreach (['stock_item_net_no_seq', 'manager_employee_code_seq', 'supervisor_employee_code_seq',
        'worker_employee_code_seq', 'driver_employee_code_seq'] as $sequence) {
        $assertTarget($database);
        $database->statement('ALTER SEQUENCE iomdms.'.$sequence.' RESTART WITH 1');
    }

    $userId = (string) Str::uuid();
    $timestamp = now()->toIso8601String();
    $hash = Hash::make($password);
    if (! Hash::check($password, $hash)) {
        throw new RuntimeException('Initial password hash failed verification.');
    }

    $database->table('iomdms.system_users')->insert([
        'user_id' => $userId,
        'name' => 'Vismal',
        'email' => 'vismal@example.com',
        'password_hash' => $hash,
        'role' => 'admin',
        'account_status' => 'active',
        'email_verified_at' => $timestamp,
        'password_set_at' => $timestamp,
    ]);
    $database->table('iomdms.admins')->insert(['user_id' => $userId]);

    foreach (['Veyangoda', 'Gampaha', 'Nittambuwa', 'Minuwangoda', 'Ja Ela', 'Migamuwa', 'Mirigama'] as $index => $zone) {
        $database->table('iomdms.zones')->insert(['zone_name' => $zone, 'delivery_day' => $index + 1]);
    }
});

echo "Prepared testing baseline in {$target}.\n";
