<?php

namespace App\ServiceDesk;

use RuntimeException;

final class ExternalLinkBackup
{
    public static function write(string $file, #[\SensitiveParameter] string $json): void
    {
        $temporary = dirname($file) . DIRECTORY_SEPARATOR . '.external-links-' . bin2hex(random_bytes(16));
        $mask = umask(0o077);
        try {
            $handle = fopen($temporary, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new RuntimeException('Could not create the external links file.');
        }
        try {
            try {
                if (fwrite($handle, $json) !== strlen($json) || !fflush($handle) || !fsync($handle)) {
                    throw new RuntimeException('Could not write the external links file.');
                }
            } finally {
                fclose($handle);
            }
            if (file_exists($file) || is_link($file) || !rename($temporary, $file)) {
                throw new RuntimeException('Could not publish the external links file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
