<?php

declare(strict_types=1);

use Dotenv\Dotenv;

require $argv[1];

try {
    $contents = file_get_contents($argv[2]);
    $password = is_string($contents) ? (Dotenv::parse($contents)['TDS_DEMO_PASSWORD'] ?? '') : '';
    if ($password === '' || preg_match('/[\x00-\x1f\x7f]/', $password)) {
        throw new RuntimeException();
    }
} catch (Throwable) {
    fwrite(STDERR, "Set a single-line TDS_DEMO_PASSWORD in the app's local .env.\n");
    exit(1);
}

echo $password;
