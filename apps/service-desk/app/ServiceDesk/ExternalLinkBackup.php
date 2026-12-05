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
            // A hard link publishes the complete file and fails if the destination already exists,
            // even if another export creates it after this check.
            if (file_exists($file) || is_link($file) || !link($temporary, $file)) {
                throw new RuntimeException('Could not publish the external links file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
