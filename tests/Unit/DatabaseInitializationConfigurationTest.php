<?php

use App\Actions\IomdmsDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

test('URL-only Neon initialization resolves remote credentials before clearing the URL', function () {
    $settings = IomdmsDatabase::connectionSettings([
        'driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'local_default', 'port' => '5433',
        'url' => 'postgresql://fixture:synthetic%23value@ep-fixture-pooler.neon.tech/iomdms_shared?sslmode=require',
        'search_path' => 'public', 'sslrootcert' => '/trusted/ca.pem',
    ], 'iomdms_shared', true);

    expect($settings)->toMatchArray([
        'url' => null, 'host' => 'ep-fixture-pooler.neon.tech', 'database' => 'iomdms_shared',
        'username' => 'fixture', 'password' => 'synthetic#value', 'port' => 5432,
        'sslmode' => 'verify-full', 'sslrootcert' => '/trusted/ca.pem', 'search_path' => 'public',
    ]);
});

test('incomplete mismatched or redirected Neon URLs fail before any connection', function (?string $url) {
    expect(fn () => IomdmsDatabase::connectionSettings([
        'driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'iomdms_shared', 'url' => $url,
    ], 'iomdms_shared', true))->toThrow(RuntimeException::class);
})->with([
    null, '', 'not-a-connection-url',
    'postgresql://fixture:synthetic@ep-fixture.neon.tech/',
    'postgresql://fixture@ep-fixture.neon.tech/iomdms_shared',
    'postgresql://fixture:synthetic@ep-fixture.neon.tech/another_database',
    'postgresql://fixture:synthetic@ep-fixture.neon.tech/iomdms_shared?host=127.0.0.1',
    'mysql://fixture:synthetic@ep-fixture.neon.tech/iomdms_shared',
    'postgresql://fixture:synthetic@127.0.0.1/iomdms_shared',
]);

test('explicit split Neon settings also enforce TLS and reject incomplete credentials', function () {
    $settings = ['driver' => 'pgsql', 'host' => 'ep-fixture.neon.tech', 'database' => 'iomdms_shared',
        'username' => 'fixture', 'password' => 'synthetic', 'sslmode' => 'disable', 'search_path' => 'public'];
    expect(IomdmsDatabase::connectionSettings($settings, 'iomdms_shared', true)['sslmode'])->toBe('verify-full');
    unset($settings['password']);
    expect(fn () => IomdmsDatabase::connectionSettings($settings, 'iomdms_shared', true))->toThrow(RuntimeException::class);
});

test('an incomplete Neon URL cannot inherit a local password', function () {
    expect(fn () => IomdmsDatabase::connectionSettings([
        'driver' => 'pgsql', 'host' => '127.0.0.1', 'username' => 'local-fixture', 'password' => 'synthetic-local-only',
        'url' => 'postgresql://fixture@ep-fixture.neon.tech/iomdms_shared',
    ], 'iomdms_shared', true))->toThrow(RuntimeException::class, 'local credential fallback is forbidden');
});

test('ordinary split local configuration retains explicit installation targets', function () {
    expect(IomdmsDatabase::connectionSettings(['driver' => 'pgsql', 'host' => '127.0.0.1',
        'database' => 'postgres', 'username' => 'fixture', 'password' => '', 'search_path' => 'public'], 'isolated_install'))
        ->toMatchArray(['database' => 'isolated_install', 'host' => '127.0.0.1', 'url' => null, 'search_path' => 'public']);
});

test('database config prefers DATABASE_URL and falls back to DB_URL when empty', function () {
    $repository = Env::getRepository();
    $previous = ['DATABASE_URL' => $repository->get('DATABASE_URL'), 'DB_URL' => $repository->get('DB_URL')];
    try {
        $repository->set('DB_URL', 'postgresql://fixture:synthetic@ep-fallback.neon.tech/iomdms_shared');
        $repository->set('DATABASE_URL', 'postgresql://fixture:synthetic@ep-primary.neon.tech/iomdms_shared');
        expect((require config_path('database.php'))['connections']['pgsql']['url'])->toBe($repository->get('DATABASE_URL'));
        $repository->set('DATABASE_URL', '');
        expect((require config_path('database.php'))['connections']['pgsql']['url'])->toBe($repository->get('DB_URL'));
        $repository->clear('DATABASE_URL');
        expect((require config_path('database.php'))['connections']['pgsql']['url'])->toBe($repository->get('DB_URL'));
    } finally {
        foreach ($previous as $name => $value) {
            $value === null ? $repository->clear($name) : $repository->set($name, $value);
        }
    }
});

test('explicit Neon initialization refuses an unselected environment before opening a connection', function () {
    $previous = app()->environmentFile();
    app()->loadEnvironmentFrom('.env');
    DB::shouldReceive('getDefaultConnection')->once()->andReturn('pgsql');
    DB::shouldReceive('setDefaultConnection')->once()->with('pgsql');
    DB::shouldReceive('purge')->once()->with('iomdms_install');
    DB::shouldNotReceive('connection');
    try {
        $this->artisan('iomdms:database', ['--database' => 'iomdms_shared', '--env' => 'neon.local'])
            ->expectsOutput('Select --env=neon.local with uncached configuration before initializing Neon.')
            ->assertFailed();
    } finally {
        app()->loadEnvironmentFrom($previous);
    }
});
