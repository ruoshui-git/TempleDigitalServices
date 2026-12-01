<?php

namespace App\Models;

use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $public_id
 * @property string $path
 * @property string $sha256
 * @property string $mime
 * @property int|null $pages
 */
final class ManualAsset extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    protected $hidden = ['id', 'path'];
}
