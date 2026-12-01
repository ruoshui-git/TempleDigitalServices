<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\LaravelPdf\Drivers\ChromeDriver;
use Spatie\LaravelPdf\PdfOptions;

final class PdfChromeDriver extends ChromeDriver
{
    public function generatePdf(string $html, ?string $headerHtml, ?string $footerHtml, PdfOptions $options): string
    {
        $directory = Storage::disk('local')->path('pdf-render/' . Str::uuid());
        File::ensureDirectoryExists($directory, 0o700);
        $lock = null;
        $browser = null;

        try {
            $lock = PdfAttemptLock::acquire($directory . '/' . PdfAttemptLock::FILE);
            $document = $directory . '/document.html';
            if (File::put($document, $html) !== strlen($html)) {
                throw new RuntimeException('Could not write private PDF source.');
            }

            // Local navigation keeps both complete OTFs out of PHP memory and off the network.
            $browser = $this->createBrowser();
            $page = $browser->createPage();
            $timeout = $this->config['timeout'] ?? 60_000;
            $page->navigate(self::fileUrl($document))->waitForNavigation(timeout: $timeout);
            $loaded = $page->evaluate(
                'Promise.all([...document.fonts].map(face => face.load())).then(faces => faces.length === 2)',
            )->getReturnValue($timeout);

            if ($loaded !== true) {
                throw new RuntimeException('The PDF must load both bundled font weights.');
            }

            $this->waitForReadiness($page, $options);

            return $page->pdf($this->buildPdfOptions($headerHtml, $footerHtml, $options))->getRawBinary(
                $this->config['operation_timeout'] ?? 60_000,
            );
        } finally {
            try {
                $browser?->close();
            } finally {
                if ($lock !== null) {
                    fclose($lock);
                }
                File::deleteDirectory($directory);
            }
        }
    }

    public function savePdf(
        string $html,
        ?string $headerHtml,
        ?string $footerHtml,
        PdfOptions $options,
        string $path,
    ): void {
        $contents = $this->generatePdf($html, $headerHtml, $footerHtml, $options);
        if (File::put($path, $contents) !== strlen($contents)) {
            throw new RuntimeException('Could not write PDF output.');
        }
    }

    public static function fileUrl(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = explode('/', $path);
        $encoded = array_map(rawurlencode(...), $parts);

        // A Windows drive letter keeps its colon in a file URL.
        if (preg_match('/^[A-Za-z]:$/D', $parts[0]) === 1) {
            $encoded[0] = $parts[0];
            array_unshift($encoded, '');
        }

        return 'file://' . implode('/', $encoded);
    }
}
