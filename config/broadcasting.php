<?php

return [
    'default' => 'null',
    'connections' => [
        'null' => ['driver' => 'null'],
        'spike-reverb' => [
            'driver' => 'reverb',
            'app_id' => env('REVERB_APP_ID'),
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'options' => ['host' => '127.0.0.1', 'port' => 8086, 'scheme' => 'http', 'useTLS' => false],
        ],
    ],
];
