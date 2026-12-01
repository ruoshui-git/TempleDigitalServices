<?php

declare(strict_types=1);

namespace App\Support;

use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfReader\PageBoundaries;

final class PdfPageAppender
{
    /** Import original pages as PDF form XObjects and append the certificate. */
    public function append(string $reviewed, string $certificate, string $destination): void
    {
        $pdf = new Fpdi();
        $pdf->SetAutoPageBreak(false);

        foreach ([$reviewed, $certificate] as $source) {
            $pageCount = $pdf->setSourceFile($source);

            for ($number = 1; $number <= $pageCount; $number++) {
                // An added transparency group changes antialiasing around the demo watermark.
                $template = $pdf->importPage($number, PageBoundaries::CROP_BOX, false);
                $size = $pdf->getTemplateSize($template);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useImportedPage($template);
            }
        }

        $pdf->Output('F', $destination);
    }
}
