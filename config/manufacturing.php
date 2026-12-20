<?php

return [
    'weekly_stock_allocation' => env('WEEKLY_STOCK_ALLOCATION_ENABLED', false),
    'worker_progress' => env('WORKER_MANUFACTURING_PROGRESS_ENABLED', false),
    'verification' => env('MANUFACTURING_VERIFICATION_ENABLED', false),
    'stock_handover' => env('STOCK_HANDOVER_ENABLED', false),
];
