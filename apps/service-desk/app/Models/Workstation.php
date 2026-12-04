<?php

namespace App\Models;

use App\Models\Concerns\HasDeskPublicId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Date;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $device_token_hash
 * @property string|null $paired_at
 * @property string|null $device_expires_at
 * @property string|null $last_seen_at
 * @property int|null $battery_level
 * @property bool|null $battery_charging
 * @property string|null $battery_reported_at
 * @property int $session_generation
 * @property string $generation_changed_at
 * @property int|null $active_session_id
 * @property-read ServiceSession|null $activeSession
 */
final class Workstation extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    protected $hidden = [
        'id',
        'device_token_hash',
        'active_session_id',
        'battery_level',
        'battery_charging',
        'battery_reported_at',
    ];

    protected function casts(): array
    {
        return ['battery_level' => 'integer', 'battery_charging' => 'boolean'];
    }

    /** @return array{presence: 'online'|'stale'|'offline', paired: bool, battery: array{level: int, charging: bool}|null} */
    public function connectionStatus(CarbonInterface $now): array
    {
        $age = $this->last_seen_at === null
            ? INF
            : $now->getTimestamp() - Date::parse($this->last_seen_at, 'UTC')->getTimestamp();

        $presence = match (true) {
            $age <= 5 => 'online',
            $age <= 30 => 'stale',
            default => 'offline',
        };
        $paired = $this->device_expires_at !== null && $this->device_expires_at > $now->format('Y-m-d H:i:s');
        $recentBattery =
            $this->battery_reported_at !== null
            && $this->battery_reported_at >= $now->copy()->subSeconds(60)->format('Y-m-d H:i:s');

        return [
            'presence' => $presence,
            'paired' => $paired,
            'battery' =>
                $paired
                && $presence !== 'offline'
                && $recentBattery
                && $this->battery_level !== null
                && $this->battery_charging !== null
                    ? ['level' => $this->battery_level, 'charging' => $this->battery_charging]
                    : null,
        ];
    }

    /** @return BelongsTo<ServiceSession, $this> */
    public function activeSession(): BelongsTo
    {
        return $this->belongsTo(ServiceSession::class, 'active_session_id');
    }
}
