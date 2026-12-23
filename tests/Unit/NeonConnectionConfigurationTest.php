<?php

use App\Console\Commands\CheckNeonConnection;

test('Neon checks enforce verified TLS and preserve the configured schema path', function () {
    $configuration = CheckNeonConnection::readOnlyConfiguration([
        'driver' => 'pgsql',
        'url' => 'postgresql://fixture:synthetic@ep-example.aws.neon.tech/neondb?sslmode=require',
        'search_path' => 'public',
        'sslrootcert' => '/trusted/ca.pem',
        'server_options' => ['anything' => 'unsafe'],
        'connect_via_database' => 'another_database',
        'connect_via_port' => 5433,
    ]);

    expect($configuration)
        ->toMatchArray([
            'driver' => 'pgsql', 'database' => 'neondb', 'url' => null,
            'sslmode' => 'verify-full', 'sslrootcert' => '/trusted/ca.pem',
            'search_path' => 'public',
        ])
        ->not->toHaveKeys(['server_options', 'connect_via_database', 'connect_via_port']);
});

test('Neon checks reject absent URLs and non-Neon connections before connecting', function (?string $url) {
    expect(fn () => CheckNeonConnection::readOnlyConfiguration(['driver' => 'pgsql', 'url' => $url]))
        ->toThrow(RuntimeException::class);
})->with([
    null,
    '',
    'postgresql://fixture:synthetic@127.0.0.1/iomdms',
    'postgresql://fixture:synthetic@ep-example.aws.neon.tech.evil.example/neondb',
    'mysql://fixture:synthetic@ep-example.aws.neon.tech/neondb',
]);
