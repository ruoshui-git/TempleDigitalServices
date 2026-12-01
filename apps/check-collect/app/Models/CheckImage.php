<?php

namespace App\Models;

use App\Enums\PhotoSide;
use App\Enums\VersionStatus;

/**
 * @property-read int $id
 * @property-read int $check_id
 * @property-read int $check_version
 * @property-read int $uploaded_in_version
 * @property-read PhotoSide $side
 * @property-read string $path
 * @property-read string $sha256
 * @property-read string $mime
 * @property-read int $width
 * @property-read int $height
 * @property-read int $bytes
 * @property-read VersionStatus $status
 * @property-read string $uploaded_by_type
 * @property-read string $uploaded_by_id
 * @property-read string $created_at
 */
final class CheckImage extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'check_images';

    protected $hidden = ['id', 'check_id', 'path', 'uploaded_by_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'side' => PhotoSide::class,
            'status' => VersionStatus::class,
        ];
    }
}
