<?php

namespace App\Models;

/**
 * @property-read int $batch_id
 * @property-read int $report_revision
 * @property-read string $kind
 * @property-read int $submitted_by
 * @property-read string $submitted_at
 * @property-read string $confirmation_text_zh
 * @property-read string $confirmation_text_en
 */
final class BatchHandover extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'batch_handovers';

    protected $hidden = ['submitted_by', 'initial_report_revision', 'batch_id'];

    public $incrementing = false;

    protected $primaryKey = null;
}
