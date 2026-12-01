<?php

namespace App\Models;

use App\Enums\CheckSource;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\Verification;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $location_id
 * @property-read CheckSource $source
 * @property-read int|null $created_by_user_id
 * @property-read string $created_at
 * @property-read CheckStatus $status
 * @property-read Custody $custody
 * @property-read Verification $verification
 * @property-read string|null $verification_note
 * @property-read string|null $member_name
 * @property-read string|null $payer_name
 * @property-read string|null $contact
 * @property-read string|null $check_number
 * @property-read string|null $check_number_sort
 * @property-read string|null $check_date
 * @property-read int|null $amount_cents
 * @property-read int|null $purpose_category_id
 * @property-read string|null $custom_purpose
 * @property-read string|null $notes
 * @property-read string|null $staff_notes
 * @property-read int|null $batch_id
 * @property-read int|null $replaces_check_id
 * @property-read int|null $possible_duplicate_of_id
 * @property-read int|null $duplicate_dismissed_by
 * @property-read bool $front_required
 * @property-read bool $back_required
 * @property-read int|null $current_version
 * @property-read int|null $current_evidence_id
 * @property-read string|null $submitted_at
 * @property-read string|null $accepted_at
 * @property-read int|null $accepted_by
 * @property-read int $revision
 */
final class Check extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'checks';

    protected $hidden = [
        'duplicate_dismissed_by',
        'accepted_by',
        'current_version_state',
        'id',
        'location_id',
        'created_by_user_id',
        'purpose_category_id',
        'batch_id',
        'replaces_check_id',
        'possible_duplicate_of_id',
        'current_evidence_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => CheckSource::class,
            'status' => CheckStatus::class,
            'custody' => Custody::class,
            'verification' => Verification::class,
            'front_required' => 'boolean',
            'back_required' => 'boolean',
        ];
    }
}
