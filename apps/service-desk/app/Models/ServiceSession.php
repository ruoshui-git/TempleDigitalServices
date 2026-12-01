<?php

namespace App\Models;

use App\Enums\ServiceSessionStatus;
use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use stdClass;

/**
 * @property int $id
 * @property string $public_id
 * @property int $workstation_id
 * @property int $generation
 * @property int $employee_id
 * @property ServiceSessionStatus $status
 * @property int $revision
 * @property stdClass $screen
 * @property stdClass|null $draft
 * @property int $draft_seq
 * @property stdClass|null $response
 * @property stdClass|null $last_response
 * @property string $started_at
 * @property string|null $ended_at
 * @property string|null $end_reason
 * @property-read Workstation $workstation
 * @property-read User $employee
 */
final class ServiceSession extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ServiceSessionStatus::class,
            'screen' => 'object',
            'draft' => 'object',
            'response' => 'object',
            'last_response' => 'object',
        ];
    }

    /** @return BelongsTo<Workstation, $this> */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }
}
