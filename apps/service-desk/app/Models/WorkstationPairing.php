<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $workstation_id
 * @property string $code_hash
 * @property string $expires_at
 * @property string|null $consumed_at
 */
final class WorkstationPairing extends Model
{
    public $timestamps = false;

    protected $hidden = ['id', 'workstation_id', 'code_hash'];
}
