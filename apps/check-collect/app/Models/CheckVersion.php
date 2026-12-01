<?php

namespace App\Models;

use App\Enums\VersionStatus;

/**
 * @property-read int $check_id
 * @property-read int $version
 * @property-read string $data
 * @property-read VersionStatus $status
 * @property-read string $created_by_type
 * @property-read string $created_by_id
 * @property-read string $created_at
 */
final class CheckVersion extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'check_versions';

    protected $hidden = ['check_id', 'created_by_id'];

    public $incrementing = false;

    protected $primaryKey = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => VersionStatus::class,
        ];
    }
}
