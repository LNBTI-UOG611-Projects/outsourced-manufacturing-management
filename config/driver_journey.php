<?php

return [
    'arrival_radius_m' => 100,
    'maximum_accuracy_m' => 50,
    'maximum_reading_age_seconds' => 60,
    'simulate_arrival' => env('DRIVER_SIMULATED_ARRIVAL_ENABLED', false),
];
