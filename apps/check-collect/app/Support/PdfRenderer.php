<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Config;
use RuntimeException;
use Spatie\LaravelPdf\Facades\Pdf;

final class PdfRenderer
{
    /** @param array<string, mixed> $data Trusted Blade view data */
    public function render(string $view, array $data, string $destination): void
    {
        $pdf = Pdf::view($view, array_merge($data, [
            'pdfRegularFont' => $this->font('Regular'),
            'pdfBoldFont' => $this->font('Bold'),
            'pdfDemo' => config('laravel-pdf.demo') === true,
        ]))
            ->setDriver(new PdfChromeDriver(Config::array('laravel-pdf.chrome')))
            ->paperSize(210, 297)
            ->margins(18, 18, 18, 18);

        $pdf->save($destination);
    }

    private function font(string $weight): string
    {
        $path = realpath(base_path("../../packages/design/fonts/NotoSansCJKsc-{$weight}.otf"));

        if ($path === false || !is_readable($path)) {
            throw new RuntimeException('PDF font unavailable. Fetch the locked fonts before rendering.');
        }

        return PdfChromeDriver::fileUrl($path);
    }
}
