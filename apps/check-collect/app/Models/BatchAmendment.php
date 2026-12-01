<?php

namespace App\Models;

/**
 * @property-read int $batch_id
 * @property-read int $report_revision
 * @property-read int $position
 * @property-read int $check_id
 * @property-read string $field
 * @property-read string $before_json
 * @property-read string $after_json
 * @property-read string $reason
 * @property-read int $amended_by
 * @property-read string $amended_at
 */
final class BatchAmendment extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'batch_amendments';

    protected $hidden = ['amended_by', 'batch_id', 'check_id'];

    public $incrementing = false;

    protected $primaryKey = null;
}
