<?php

namespace App\CheckCollect\Reports;

use App\Models\BatchReport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ReportWorkbook
{
    /** @param array<string, mixed> $manifest */
    public static function build(BatchReport $report, array $manifest): TemporaryExport
    {
        $output = new TemporaryExport();
        $book = new Spreadsheet();
        try {
            $records = $book->getActiveSheet();
            $records->setTitle('支票记录')->freezePane('A2');
            $headings = [
                'seq',
                'member',
                'payer',
                'number',
                'date',
                'purpose',
                'amount',
                'notes',
                'divergence_heading',
            ];
            foreach ($headings as $index => $heading) {
                $column = chr(ord('A') + $index);
                self::text($records, $column . '1', __('batches.' . $heading, [], 'zh_CN'));
                $records->getColumnDimension($column)->setAutoSize(true);
            }
            $records->getStyle('A1:I1')->getFont()->setBold(true);
            $line = 2;
            foreach ($manifest['rows'] as $row) {
                self::row($records, $row, $line);
                $line++;
            }
            $last = $line - 1;
            $records->getStyle("E2:E$last")->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            $records->getStyle("G2:G$line")->getNumberFormat()->setFormatCode('#,##0.00');
            $records->getStyle("H$line")->getNumberFormat()->setFormatCode('#,##0.00');
            $records->setCellValueExplicit("A$line", $manifest['totals']['count'], DataType::TYPE_NUMERIC);
            self::text($records, "F$line", self::label('spreadsheet_total'));
            $records->setCellValueExplicit("G$line", "=SUM(G2:G$last)", DataType::TYPE_FORMULA);
            $records->setCellValueExplicit("H$line", $manifest['totals']['amount_cents'] / 100, DataType::TYPE_NUMERIC);
            self::text($records, "I$line", self::label('recorded_total'));
            $records->getStyle("A$line:I$line")->getFont()->setBold(true);

            $metadata = $book->createSheet()->setTitle('元数据');
            self::metadata($metadata, [
                'batch_public_id' => $manifest['batch']['public_id'],
                'report_revision' => $report->report_revision,
                'generated_at' => $report->generated_at,
                'manifest_sha256' => $report->manifest_sha256,
                'pdf_sha256' => $report->pdf_sha256,
                self::label('batch_code') => $manifest['batch']['code'],
            ]);
            new Xlsx($book)->save($output->path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $output;
    }

    private static function label(string $name): string
    {
        $key = 'batches.' . $name;

        return __($key, [], 'zh_CN') . ' · ' . __($key, [], 'en');
    }

    /** @param array<string, mixed> $row */
    private static function row(Worksheet $sheet, array $row, int $line): void
    {
        $sheet->setCellValueExplicit("A$line", $row['seq'], DataType::TYPE_NUMERIC);
        self::text($sheet, "B$line", $row['member_name']);
        self::text($sheet, "C$line", $row['payer_name']);
        self::text($sheet, "D$line", $row['check_number']);
        [$year, $month, $day] = array_map(intval(...), explode('-', $row['check_date']));
        $sheet->setCellValueExplicit("E$line", Date::formattedPHPToExcel($year, $month, $day), DataType::TYPE_NUMERIC);
        self::text($sheet, "F$line", $row['purpose_label_zh']);
        $sheet->setCellValueExplicit("G$line", $row['amount_cents'] / 100, DataType::TYPE_NUMERIC);
        self::text($sheet, "H$line", $row['notes']);
        self::text(
            $sheet,
            "I$line",
            $row['divergence']['amount'] || $row['divergence']['purpose']
                ? __('batches.divergence', [], 'zh_CN')
                : null,
        );
    }

    /** @param array<string, string|int> $values */
    private static function metadata(Worksheet $sheet, array $values): void
    {
        $line = 1;
        foreach ($values as $key => $value) {
            self::text($sheet, "A$line", $key);
            if (is_int($value)) {
                $sheet->setCellValueExplicit("B$line", $value, DataType::TYPE_NUMERIC);
            } else {
                self::text($sheet, "B$line", $value);
            }
            $line++;
        }
        $sheet->getColumnDimension('A')->setAutoSize(true);
        $sheet->getColumnDimension('B')->setAutoSize(true);
    }

    private static function text(Worksheet $sheet, string $cell, ?string $value): void
    {
        if ($value !== null) {
            $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
        }
    }
}
