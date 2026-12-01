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
    'fonts' => [
        'regular' => env('TDS_FONT_REGULAR_PATH', base_path('../../packages/design/fonts/NotoSansCJKsc-Regular.otf')),
        'bold' => env('TDS_FONT_BOLD_PATH', base_path('../../packages/design/fonts/NotoSansCJKsc-Bold.otf')),
    ],
    'demo' => (bool) env('APP_DEMO', false),
];
