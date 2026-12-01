<?php

return [
    'driver' => 'chrome',
    'chrome' => [
        'chrome_binary' => env('LARAVEL_PDF_CHROME_BINARY'),
        'custom_flags' => ['--allow-file-access-from-files'],
        'startup_timeout' => 60,
        'timeout' => 60_000,
        'operation_timeout' => 60_000,
    ],
    'demo' => (bool) env('APP_DEMO', false),
];
