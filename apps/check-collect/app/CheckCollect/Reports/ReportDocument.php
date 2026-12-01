<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\Data\CanonicalDocument;
use App\Support\PdfRenderer;
use Illuminate\Support\Facades\App;

final readonly class ReportDocument
{
    public function __construct(
        private PdfRenderer $renderer,
    ) {}

    public function render(CanonicalDocument $document, string $destination): void
    {
        $locale = App::currentLocale();
        App::setLocale('zh_CN');
        try {
            $this->renderer->render(
                'batches.pdf',
                [
                    'manifest' => $document->jsonSerialize(),
                    'checksum' => $document->sha256,
                    'marker' => null,
                ],
                $destination,
            );
        } finally {
            App::setLocale($locale);
        }
    }

    public static function amount(int $cents): string
    {
        return sprintf('$%s.%02d', number_format(intdiv($cents, 100), 0), $cents % 100);
    }
}
