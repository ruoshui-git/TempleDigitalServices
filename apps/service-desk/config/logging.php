<?php

use App\Support\SensitiveDataRedactor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;

return [
    'default' => 'security',

    'deprecations' => [
        'channel' => 'null',
        'trace' => false,
    ],

    'channels' => [
        'security' => [
            'driver' => 'monolog',
            'name' => 'tds',
            'handler' => StreamHandler::class,
            'handler_with' => ['stream' => storage_path('logs/security.jsonl'), 'useLocking' => true],
            'formatter' => JsonFormatter::class,
            'processors' => [SensitiveDataRedactor::class],
            'level' => env('LOG_LEVEL', 'info'),
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],
    ],
];
