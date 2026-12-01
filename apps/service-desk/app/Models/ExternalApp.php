<?php

namespace App\Models;

use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $public_id
 * @property string $key
 * @property string $name_zh
 * @property string $name_en
 * @property string|null $url
 * @property string|null $origin
 * @property string $mode
 * @property string|null $note
 * @property string $status
 */
final class ExternalApp extends Model
{
    use HasDeskPublicId;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $hidden = ['url', 'origin'];
}
