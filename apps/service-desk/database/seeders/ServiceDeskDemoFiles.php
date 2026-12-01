<?php

namespace Database\Seeders;

use App\ServiceDesk\SignAgreement;
use App\Support\CanonicalJson;
use App\Support\PdfPageAppender;
use FPDF;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

final class ServiceDeskDemoFiles
{
    public static function card(string $text): string
    {
        $font = 5;
        $width = 320;
        $image = imagecreatetruecolor($width, 72);
        imagesetthickness($image, 2);
        imagerectangle($image, 3, 3, $width - 4, 68, 0xffffff);
        $left = (int) (($width - (strlen($text) * imagefontwidth($font))) / 2);
        imagestring($image, $font, $left, 27, $text, 0xffffff);
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new RuntimeException('Could not encode a fictional demo image.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** @return array{string, string, stdClass} Reviewed path, signed path and certificate */
    public static function agreements(string $directory, stdClass $certificate, stdClass $values): array
    {
        $disk = Storage::disk('local');
        File::ensureDirectoryExists($disk->path($directory), 0o700);
        $reviewed = self::page('SAMPLE - Registration agreement', [
            'Fictional data for the Service Desk walkthrough.',
            'Name: ' . $values->name,
            'Phone: ' . $values->phone,
            'Registration: ' . $certificate->registration_public_id,
        ]);
        $reviewedPath = $directory . '/' . hash('sha256', $reviewed) . '.pdf';
        $signature = self::card('SAMPLE - Synthetic signature');
        $certificate->sha256 = hash('sha256', $reviewed);
        $certificate->signature_sha256 = hash('sha256', $signature);
        $certificate->intent = SignAgreement::intent();

        $signaturePath = $directory . '/signature.png';
        if (!$disk->put($signaturePath, $signature)) {
            throw new RuntimeException('Could not stage the fictional signature.');
        }
        $certificatePdf = self::page(
            'SAMPLE - Signature certificate',
            [
                'Synthetic signature for a fictional registration.',
                'Document: ' . $certificate->document_public_id,
                'Reviewed SHA-256: ' . $certificate->sha256,
                'Signed at (UTC): ' . $certificate->signed_at,
            ],
            $disk->path($signaturePath),
        );
        $files = [
            $reviewedPath => $reviewed,
            $directory . '/certificate.pending.pdf' => $certificatePdf,
            $directory . '/certificate.json' => CanonicalJson::encode($certificate),
        ];
        foreach ($files as $path => $bytes) {
            if (!$disk->put($path, $bytes)) {
                throw new RuntimeException('Could not stage the fictional agreement files.');
            }
        }

        $pending = $disk->path($directory . '/signed.pending.pdf');
        $source = $disk->path($directory . '/certificate.pending.pdf');
        app(PdfPageAppender::class)->append($disk->path($reviewedPath), $source, $pending);
        $sha = hash_file('sha256', $pending);
        $signedPath = $directory . '/' . $sha . '.pdf';
        if ($sha === false || !File::move($pending, $disk->path($signedPath))) {
            throw new RuntimeException('Could not finalize the fictional signed agreement.');
        }
        File::delete($source);

        return [$reviewedPath, $signedPath, $certificate];
    }

    public static function directory(string $documentId): string
    {
        return 'demo/agreements/' . Str::uuid() . '/' . $documentId;
    }

    /** @param list<string> $lines */
    private static function page(string $title, array $lines, ?string $signaturePath = null): string
    {
        $pdf = new FPDF();
        $pdf->SetTitle($title);
        $pdf->SetMargins(18, 18);
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 18);
        $pdf->Cell(0, 15, $title, ln: 1);
        $pdf->SetFont('Helvetica', '', 12);
        foreach ($lines as $line) {
            $pdf->MultiCell(0, 8, $line);
        }
        if ($signaturePath !== null) {
            $pdf->Image($signaturePath, w: 100);
        }

        return $pdf->Output('S');
    }
}
