<?php

namespace App\CheckCollect\Fixtures;

use RuntimeException;

final class DemoSignature
{
    public static function png(string $sample, int $version): string
    {
        $image = imagecreatetruecolor(220, 78);
        if ($image === false) {
            throw new RuntimeException('Unable to allocate a fictional signature.');
        }
        imagefill($image, 0, 0, 0xFF_FFFF);
        imagesetthickness($image, 3);
        $stroke = hash('sha256', $sample . ':' . $version, true);
        $y = 31;
        for ($line = 0; $line < 15; $line++) {
            $next = 10 + (ord($stroke[$line]) % 37);
            imageline($image, 16 + (10 * $line), $y, 26 + (10 * $line), $next, 0x34_4751);
            $y = $next;
        }
        imagestring($image, 3, 16, 54, 'SAMPLE / VOID', 0xA3_322A);

        ob_start();
        try {
            if (!imagepng($image)) {
                throw new RuntimeException('Unable to encode a fictional signature.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
