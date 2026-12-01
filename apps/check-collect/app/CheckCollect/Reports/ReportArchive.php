<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\PrivateFile;
use App\CheckCollect\Services\FileAccess;
use App\Models\BatchReport;
use App\Models\User;
use RuntimeException;
use ZipArchive;

final readonly class ReportArchive
{
    public function __construct(
        private FileAccess $files,
    ) {}

    /** @param array<string, mixed> $manifest */
    public function build(User $actor, BatchReport $report, array $manifest): TemporaryExport
    {
        $batch = $manifest['batch']['public_id'];
        $book = ReportWorkbook::build($report, $manifest);
        $output = new TemporaryExport();
        $zip = new ZipArchive();
        if ($zip->open($output->path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('ZipArchive::open() failed.');
        }
        try {
            $hashes = [
                'report.pdf' => self::add(
                    $zip,
                    'report.pdf',
                    $this->files->pdf($actor, $batch, $report->report_revision),
                ),
                'records.xlsx' => self::addPath($zip, 'records.xlsx', $book->path),
                'manifest.json' => self::addBytes($zip, 'manifest.json', $report->manifest),
            ];
            foreach ($this->files->reportFiles($actor, $batch, $report->report_revision) as [$id, $slot, $file]) {
                $name = match ($slot) {
                    'front', 'back' => "images/{$id}/{$slot}.jpg",
                    'signature' => "signatures/{$id}.png",
                    'acknowledgment' => "acknowledgments/{$id}.json",
                };
                $hashes[$name] = self::add($zip, $name, $file);
            }
            ksort($hashes, SORT_STRING);
            $lines = '';
            foreach ($hashes as $name => $hash) {
                $lines .= "{$hash}  {$name}\n";
            }
            self::addBytes($zip, 'files.sha256', $lines);
        } finally {
            $closed = $zip->close();
        }
        if (!$closed) {
            throw new RuntimeException('ZipArchive::close() failed.');
        }

        return $output;
    }

    private static function add(ZipArchive $zip, string $name, PrivateFile $file): string
    {
        $path = $file->bytes === null ? ReportResponse::path($file) : null;
        $hash = $path === null ? hash('sha256', (string) $file->bytes) : hash_file('sha256', $path);
        if ($hash === false || !hash_equals($file->sha256, $hash)) {
            ContractError::Scope->fail();
        }

        return $path === null
            ? self::addBytes($zip, $name, (string) $file->bytes)
            : self::addPath($zip, $name, $path, $hash);
    }

    private static function addPath(ZipArchive $zip, string $name, string $path, ?string $knownHash = null): string
    {
        $hash = $knownHash ?? hash_file('sha256', $path);
        if ($hash === false || !$zip->addFile($path, $name)) {
            throw new RuntimeException('ZipArchive::addFile() failed.');
        }

        return $hash;
    }

    private static function addBytes(ZipArchive $zip, string $name, string $bytes): string
    {
        if (!$zip->addFromString($name, $bytes)) {
            throw new RuntimeException('ZipArchive::addFromString() failed.');
        }

        return hash('sha256', $bytes);
    }
}
