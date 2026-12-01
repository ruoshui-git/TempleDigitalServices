<?php

namespace App\Models;

/**
 * @property-read int $check_id
 * @property-read int $seq
 * @property-read int $audit_event_id
 * @property-read string|null $reason
 * @property-read string|null $affected_fields
 */
final class CheckEvent extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'check_events';

    protected $hidden = ['check_id', 'audit_event_id'];

    public $incrementing = false;

    protected $primaryKey = null;
}
