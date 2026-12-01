<?php

namespace App\Models;

use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $device_token_hash
 * @property string|null $paired_at
 * @property string|null $device_expires_at
 * @property string|null $last_seen_at
 * @property int $session_generation
 * @property string $generation_changed_at
 * @property int|null $active_session_id
 * @property-read ServiceSession|null $activeSession
 */
final class Workstation extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    protected $hidden = ['id', 'device_token_hash', 'active_session_id'];

    /** @return BelongsTo<ServiceSession, $this> */
    public function activeSession(): BelongsTo
    {
        return $this->belongsTo(ServiceSession::class, 'active_session_id');
    }
}
