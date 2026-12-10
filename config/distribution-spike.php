<?php

return [
    'enabled' => env('DISTRIBUTION_SPIKE_ENABLED', false),
    'google_enabled' => env('DISTRIBUTION_SPIKE_GOOGLE_ENABLED', false),
    'browser_key' => env('DISTRIBUTION_SPIKE_MAPS_BROWSER_KEY'),
    'server_key' => env('DISTRIBUTION_SPIKE_ROUTES_SERVER_KEY'),
    'driver' => env('DISTRIBUTION_SPIKE_DRIVER_ID'),
    'supervisor' => env('DISTRIBUTION_SPIKE_SUPERVISOR_ID'),
    'manager' => env('DISTRIBUTION_SPIKE_MANAGER_ID'),
];
