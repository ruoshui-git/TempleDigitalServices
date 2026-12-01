<?php

namespace App\CheckCollect\Fixtures;

use App\Enums\PhotoSide;
use GdImage;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Process;

final class CheckPhotoFixtures
{
    public static function front(string $font): string
    {
        $output = TemporaryDirectory::make();
        try {
            self::write($output->path(), $font);

            return File::get($output->path('front.jpg'));
        } finally {
            $output->delete();
        }
    }

    public static function write(string $directory, string $font): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::render($directory, $font);

            return;
        }

        // Windows GD/FreeType cannot open all Unicode paths. Start in the staging
        // directory so GD opens a relative ASCII font name even with a Unicode TEMP.
        $staging = TemporaryDirectory::make();
        try {
            if (!copy($font, $staging->path('font.otf'))) {
                throw new RuntimeException('Unable to stage the fictional check font.');
            }
            $worker = <<<'PHP_WORKER'
                require base64_decode($argv[1]);
                App\CheckCollect\Fixtures\CheckPhotoFixtures::render(base64_decode($argv[2]), 'font.otf');
                PHP_WORKER;

            // Carry Unicode paths as ASCII arguments across the PHP CLI boundary.
            $process = new Process(
                [PHP_BINARY, '-r', $worker, base64_encode(base_path('vendor/autoload.php')), base64_encode($directory)],
                $staging->path(),
                ['GDFONTPATH' => './'],
            );
            $process->mustRun();
        } finally {
            // The child has exited, releasing FreeType's cached font handle.
            $staging->delete();
        }
    }

    /** @internal Also called by the isolated GD worker on Windows. */
    public static function render(string $directory, string $font): void
    {
        foreach (PhotoSide::cases() as $side) {
            $path = $directory . '/' . $side->value . '.jpg';
            if (!imagejpeg(self::draw($side, $font), $path, 92)) {
                throw new RuntimeException('Unable to write a fictional check photo.');
            }
        }
    }

    private static function draw(PhotoSide $side, string $font): GdImage
    {
        $image = imagecreatetruecolor(1680, 1000);
        if ($image === false) {
            throw new RuntimeException('Unable to allocate a fictional check photo.');
        }

        $ink = 0x33_2E27;
        $void = 0xA3_322A;
        imagefill($image, 0, 0, 0xDE_D9D0);
        imagefilledrectangle($image, 78, 138, 1602, 862, 0xFB_F6EF);
        imagerectangle($image, 95, 155, 1585, 845, 0x94_8B7E);
        imageline($image, 150, 315, 1530, 315, 0x94_8B7E);
        imageline($image, 150, 730, 1530, 730, 0x94_8B7E);

        self::label($image, $font, 40, 150, 240, $ink, 'Fictional Paper Bank');
        self::label($image, $font, 25, 150, 285, $ink, 'TRAINING DOCUMENT ONLY');
        self::label($image, $font, 26, 1080, 245, $ink, $side === PhotoSide::Front ? 'FRONT / 正面' : 'BACK / 背面');
        if ($side === PhotoSide::Front) {
            self::label($image, $font, 28, 150, 395, $ink, 'Payer: Sample Member');
            self::label($image, $font, 28, 985, 395, $ink, '2026-01-15   #00042');
            self::label($image, $font, 28, 150, 685, $ink, 'Pay to: Fictional Temple');
            self::label($image, $font, 35, 1180, 685, $ink, '$123.45');
        } else {
            self::label($image, $font, 28, 150, 395, $ink, 'Sample endorsement area');
            self::label($image, $font, 28, 150, 685, $ink, 'Training use only');
        }
        self::label($image, $font, 66, 238, 593, $void, 'SAMPLE · VOID · 演示');
        self::label($image, $font, 28, 150, 798, $ink, '000000000  000000000000  000000');

        return $image;
    }

    // The signature mirrors GD's text coordinates and style.
    // @mago-expect lint:excessive-parameter-list
    private static function label(
        GdImage $image,
        string $font,
        int $size,
        int $x,
        int $y,
        int $color,
        string $text,
    ): void {
        if (imagettftext($image, $size, 0, $x, $y, $color, $font, $text) === false) {
            throw new RuntimeException('Unable to draw the fictional check label.');
        }
    }
}
