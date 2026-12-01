<?php

declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

require 'vendor/autoload.php';

[$script, $workbookPath, $archivePath] = $argv;
$workbook = IOFactory::load($workbookPath);
$sheet = $workbook->getSheetByName('支票记录');
$totalRow = $sheet->getHighestDataRow();
$rows = [];
for ($line = 2; $line < $totalRow; $line++) {
    $check = $sheet->getCell("D$line");
    $date = $sheet->getCell("E$line");
    $amount = $sheet->getCell("G$line");
    if ($check->getDataType() !== DataType::TYPE_STRING ||
        $date->getDataType() !== DataType::TYPE_NUMERIC ||
        $amount->getDataType() !== DataType::TYPE_NUMERIC) {
        throw new RuntimeException('The demo workbook did not preserve the check, date and amount types.');
    }
    $rows[] = [
        'number' => $check->getValue(),
        'date' => Date::excelToDateTimeObject($date->getValue())->format('Y-m-d'),
        'amount_cents' => (int) round($amount->getValue() * 100),
    ];
}

$archive = new ZipArchive();
if ($archive->open($archivePath) !== true) {
    throw new RuntimeException('Could not open the demo archive.');
}

$hashes = [];
foreach (explode("\n", trim($archive->getFromName('files.sha256'))) as $line) {
    [$hash, $entry] = explode('  ', $line, 2);
    $bytes = $archive->getFromName($entry);
    if ($bytes === false || !hash_equals($hash, hash('sha256', $bytes))) {
        throw new RuntimeException('An archived file failed its recorded checksum.');
    }
    $hashes[$entry] = $hash;
}
if (count($hashes) + 1 !== $archive->numFiles) {
    throw new RuntimeException('The demo archive has unexpected entries.');
}

echo json_encode([
    'manifest' => json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR),
    'hashes' => $hashes,
    'workbook_rows' => $rows,
    'workbook_count' => $sheet->getCell("A$totalRow")->getValue(),
    'workbook_total_cents' => (int) round($sheet->getCell("H$totalRow")->getValue() * 100),
], JSON_THROW_ON_ERROR);
