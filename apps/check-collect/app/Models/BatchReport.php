<?php

namespace App\Models;

use App\Enums\ReportKind;

/**
 * @property-read int $batch_id
 * @property-read int $report_revision
 * @property-read ReportKind $kind
 * @property-read int|null $base_report_revision
 * @property-read string $manifest
 * @property-read string $manifest_sha256
 * @property-read string $pdf_path
 * @property-read string $pdf_sha256
 * @property-read string $generated_at
 * @property-read string|null $invalidated_at
 * @property-read string|null $invalidation_reason
 */
final class BatchReport extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'batch_reports';

    protected $hidden = ['batch_id', 'pdf_path'];

    public $incrementing = false;

    protected $primaryKey = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ReportKind::class,
        ];
    }
}
