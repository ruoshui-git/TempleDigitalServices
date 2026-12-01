<?php

namespace App\CheckCollect\Reports;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class TemporaryExport
{
    public readonly string $path;

    public function __construct()
    {
        $directory = Storage::disk('local')->path('batch-export-tmp');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Private export directory unavailable.');
        }
        $path = tempnam($directory, 'batch-');
        if ($path === false || dirname($path) !== realpath($directory)) {
            if ($path !== false) {
                unlink($path);
            }
            throw new RuntimeException('Private export file unavailable.');
        }
        $this->path = $path;
    }

    public function __destruct()
    {
        $this->remove();
    }

    public function remove(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
