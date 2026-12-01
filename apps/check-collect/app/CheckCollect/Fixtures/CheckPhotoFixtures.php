<?php

namespace App\CheckCollect\Fixtures;

use App\Enums\PhotoSide;
use GdImage;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Process\Process;

/** @phpstan-type Details array{payer: string, number: string, date: string, amount: string, unclear?: bool} */
// Keep the platform and GD failure checks beside the fixture rendering.
// @mago-expect lint:cyclomatic-complexity
final class CheckPhotoFixtures
{
    private const array DEFAULT_CHECK = [
        'payer' => 'Sample Member',
        'number' => '00042',
        'date' => '2026-01-15',
        'amount' => '123.45',
    ];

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

    /** @param array<string, Details> $checks Directory names for the requested fictional pairs. */
    public static function write(string $directory, string $font, array $checks = []): void
    {
        foreach (array_keys($checks) as $key) {
            File::ensureDirectoryExists($directory . '/' . $key, 0o700);
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            self::render($directory, $font, $checks);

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
                $checks = json_decode(file_get_contents('checks.json'), true, flags: JSON_THROW_ON_ERROR);
                App\CheckCollect\Fixtures\CheckPhotoFixtures::render(base64_decode($argv[2]), 'font.otf', $checks);
                PHP_WORKER;
            File::put($staging->path('checks.json'), json_encode($checks, JSON_THROW_ON_ERROR));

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

    /**
     * @internal Also called by the isolated GD worker on Windows.
     * @param array<string, Details> $checks
     */
    public static function render(string $directory, string $font, array $checks): void
    {
        if ($checks === []) {
            self::pair($directory, $font, self::DEFAULT_CHECK);
            self::save($directory . '/front-blurred.jpg', self::draw(PhotoSide::Front, $font, [
                ...self::DEFAULT_CHECK,
                'unclear' => true,
            ]));

            return;
        }

        foreach ($checks as $key => $details) {
            self::pair($directory . '/' . $key, $font, $details);
        }
    }

    /** @param Details $details */
    private static function pair(string $directory, string $font, array $details): void
    {
        foreach (PhotoSide::cases() as $side) {
            self::save($directory . '/' . $side->value . '.jpg', self::draw($side, $font, $details));
        }
    }

    private static function save(string $path, GdImage $image): void
    {
        if (!imagejpeg($image, $path, 92)) {
            throw new RuntimeException('Unable to write a fictional check photo.');
        }
    }

    /** @param Details $details */
    private static function draw(PhotoSide $side, string $font, array $details): GdImage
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
            self::label($image, $font, 28, 150, 395, $ink, 'Payer: ' . $details['payer']);
            self::label($image, $font, 28, 985, 395, $ink, $details['date'] . '   #' . $details['number']);
            self::label($image, $font, 28, 150, 685, $ink, 'Pay to: Fictional Temple');
            self::label($image, $font, 35, 1180, 685, $ink, '$' . $details['amount']);
            if ($details['unclear'] ?? false) {
                $image = self::blur($image);
            }
        } else {
            self::label($image, $font, 28, 150, 395, $ink, 'Sample endorsement area');
            self::label($image, $font, 28, 985, 395, $ink, 'Check #' . $details['number']);
            self::label($image, $font, 28, 150, 685, $ink, 'Payer: ' . $details['payer']);
        }
        self::label($image, $font, 66, 238, 593, $void, 'SAMPLE · VOID · 演示');
        self::label($image, $font, 28, 150, 798, $ink, '000000000  000000000000  000000');

        return $image;
    }

    private static function blur(GdImage $image): GdImage
    {
        // Simulate an out-of-focus upload before drawing the legible safety markings.
        $small = imagescale($image, 140, 83, IMG_BILINEAR_FIXED);
        $blurred = $small === false ? false : imagescale($small, 1680, 1000, IMG_BILINEAR_FIXED);
        if ($blurred === false || !imagefilter($blurred, IMG_FILTER_GAUSSIAN_BLUR)) {
            throw new RuntimeException('Unable to blur a fictional check photo.');
        }

        return $blurred;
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
