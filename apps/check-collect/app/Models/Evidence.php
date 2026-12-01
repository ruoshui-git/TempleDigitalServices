<?php

namespace App\Models;

use App\Enums\EvidenceKind;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $check_id
 * @property-read int $version
 * @property-read EvidenceKind $type
 * @property-read string $review_digest
 * @property-read string $payload
 * @property-read string|null $signature_path
 * @property-read string|null $signature_sha256
 * @property-read string $signed_at
 * @property-read int|null $attested_by
 * @property-read string|null $superseded_at
 * @property-read string|null $superseded_reason
 */
final class Evidence extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'evidence';

    protected $hidden = ['attested_by', 'id', 'check_id', 'signature_path'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => EvidenceKind::class,
        ];
    }
}
