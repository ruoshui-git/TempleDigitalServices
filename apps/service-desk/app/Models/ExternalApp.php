<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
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
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $hidden = ['url', 'origin'];
}
