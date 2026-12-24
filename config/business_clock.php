<?php

return [
    'enabled' => env('IOMDMS_TEST_CLOCK_ENABLED', false),
    'read_private_file' => env('IOMDMS_READ_PRIVATE_CLOCK_FILE', true),
    'datetime' => env('IOMDMS_TEST_DATETIME'),
    // Test code must opt in explicitly; no environment variable enables this exception.
    'allow_in_tests' => false,
];
