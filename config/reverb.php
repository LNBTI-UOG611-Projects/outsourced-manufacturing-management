<?php

return [
    'default' => 'reverb',
    'servers' => [
        'reverb' => [
            'host' => '127.0.0.1',
            'port' => 8086,
            'hostname' => '127.0.0.1',
            'path' => '',
            'options' => ['tls' => []],
            'max_request_size' => 10000,
            'scaling' => ['enabled' => false],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],
    'apps' => [
        'provider' => 'config',
        'apps' => env('APP_ENV') === 'local' && env('DISTRIBUTION_SPIKE_ENABLED') && env('REVERB_APP_SECRET') ? [
            [
                'app_id' => env('REVERB_APP_ID'),
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'allowed_origins' => ['localhost', '127.0.0.1'],
                'ping_interval' => 15,
                'activity_timeout' => 15,
                'max_message_size' => 10000,
                'accept_client_events_from' => 'none',
            ],
        ] : [],
    ],
];
