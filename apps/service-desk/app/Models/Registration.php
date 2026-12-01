<?php

namespace App\Models;

use App\Enums\RegistrationState;
use App\Models\Concerns\HasDeskPublicId;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property RegistrationState $state
 * @property int $revision
 * @property bool $paused
 * @property stdClass|null $paused_payload
 * @property int|null $previous_registration_id
 * @property int|null $current_submission_version
 * @property int|null $current_document_version
 * @property string $created_at
 * @property string|null $ended_at
 * @property string|null $cancel_reason
 */
final class Registration extends Model
{
    use HasDeskPublicId;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['state' => RegistrationState::class, 'paused' => 'boolean', 'paused_payload' => 'object'];
    }
}
