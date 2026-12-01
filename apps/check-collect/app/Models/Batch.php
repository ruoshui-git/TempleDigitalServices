<?php

namespace App\Models;

use App\Enums\BatchStatus;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read string $code
 * @property-read string $title
 * @property-read string $report_heading
 * @property-read string|null $notes
 * @property-read int $location_id
 * @property-read BatchStatus $status
 * @property-read int $revision
 * @property-read string|null $prepared_at
 * @property-read string|null $submitted_at
 * @property-read int|null $submitted_by
 * @property-read int|null $submitted_report_revision
 */
final class Batch extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'batches';

    protected $hidden = ['submitted_by', 'id', 'location_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => BatchStatus::class,
        ];
    }
}
