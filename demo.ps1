param([ValidateSet('start','stop','verify','init','backup')][string]$Action = 'start')
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$router = Join-Path $PSScriptRoot 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
if ($Action -eq 'stop') {
    $expectedRouter = [IO.Path]::GetFullPath($router)
    foreach ($process in Get-CimInstance Win32_Process -Filter "Name='php.exe'") {
        if ($process.CommandLine -match '(?:^|\s)-S\s+127\.0\.0\.1:8020\s+"?([^"]+?server\.php)"?\s*$' -and
            [IO.Path]::GetFullPath($Matches[1]) -eq $expectedRouter) {
            Stop-Process -Id $process.ProcessId -Force -ErrorAction Stop
            Write-Output 'Demo server stopped.'
            return
        }
    }
    Write-Output 'No matching demo server found.'
    return
}
if (Test-Path bootstrap/cache/config.php) { throw 'Clear the configuration cache before using demo overrides.' }
$env:APP_ENV = 'local'
$env:APP_URL = 'http://127.0.0.1:8020'
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '5432'
$env:DB_DATABASE = 'iomdms_vismal_demo'
$env:SESSION_COOKIE = 'iomdms_vismal_demo_session'
$env:SESSION_DRIVER = 'file'
$env:CACHE_STORE = 'array'
$env:QUEUE_CONNECTION = 'sync'
$env:MAIL_MAILER = 'log'
$env:DEMO_ACTION = $Action
if ($Action -in 'init','start' -and [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains 8020) { throw 'Port 8020 is occupied.' }
@'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
$name = 'iomdms_vismal_demo';
$action = getenv('DEMO_ACTION');
if (!$app->environment('local') || $db->getConfig('url') || $db->getDriverName() !== 'pgsql' || $db->getConfig('host') !== '127.0.0.1' || $db->getDatabaseName() !== $name) {
    throw new RuntimeException('Unexpected effective demo configuration.');
}
if ($action === 'init') {
    $config = $db->getConfig();
    $config['database'] = 'postgres';
    config(['database.connections.demo_admin' => $config]);
    $admin = Illuminate\Support\Facades\DB::connection('demo_admin');
    if ($admin->scalar('select current_database()') !== 'postgres') throw new RuntimeException('Unexpected maintenance database.');
    // CREATE DATABASE fails closed if the target already exists.
    $admin->statement('CREATE DATABASE iomdms_vismal_demo TEMPLATE template0');
}
if ($db->scalar('select current_database()') !== $name || $db->scalar('select host(inet_server_addr())') !== '127.0.0.1') throw new RuntimeException('Unexpected PostgreSQL identity.');
echo "Verified local PostgreSQL database $name\n";
if ($action === 'init') {
    $db->unprepared(file_get_contents(database_path('sql/IOMDMS_confirmed_schema.sql')));
    $exit = Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [
        'database/migrations/2026_11_17_135029_add_fortify_columns_to_system_users_table.php',
        'database/migrations/2026_11_17_164143_create_password_reset_tokens_table.php',
        'database/migrations/2026_12_04_000000_add_status_to_net_types_table.php',
        'database/migrations/2026_12_04_000001_add_unique_name_index_to_net_types_table.php',
        'database/migrations/2026_12_06_000000_add_unique_worker_week_index_to_stocks_table.php',
        'database/migrations/2026_12_06_000001_create_stock_item_net_no_sequence.php',
        'database/migrations/2026_12_07_000000_create_stock_item_discrepancies_table.php',
    ], '--force' => true]);
    if ($exit !== 0) throw new RuntimeException('Demo authentication migration failed.');
    $password = bin2hex(random_bytes(12));
    $db->transaction(function () use ($password) {
        foreach (App\UserRole::cases() as $role) {
            $user = new App\Models\User(['name' => 'Demo '.$role->name, 'email' => 'demo.'. $role->value .'@example.com', 'password_hash' => $password]);
            $user->role = $role;
            $user->account_status = 'active';
            $user->email_verified_at = now();
            $user->saveOrFail();
        }
    });
    echo "Local synthetic password: $password\n";
}
if ($action === 'backup') {
    $archive = sys_get_temp_dir().DIRECTORY_SEPARATOR.$name.'-'.bin2hex(random_bytes(6)).'.dump';
    putenv('PGPASSWORD='.$db->getConfig('password'));
    $args = ['pg_dump','-w','-h','127.0.0.1','-p','5432','-U',$db->getConfig('username'),'-d',$name,'-Fc','-f',$archive];
    foreach ([$args,['pg_restore','--list',$archive],['pg_restore','--file=NUL',$archive]] as $command) {
        $proc = proc_open($command,[1=>['file','NUL','w']],$pipes);
        if (!is_resource($proc) || proc_close($proc) !== 0) throw new RuntimeException('Backup verification failed.');
    }
    echo $archive,' SHA256 ',hash_file('sha256',$archive),PHP_EOL;
}
'@ | php
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
if ($Action -eq 'start') {
    if ((Test-Path public/hot) -or !(Test-Path public/build/manifest.json)) { throw 'Stop Vite dev and build the frontend first.' }
    Set-Location public
    php -S 127.0.0.1:8020 $router
    exit $LASTEXITCODE
}
