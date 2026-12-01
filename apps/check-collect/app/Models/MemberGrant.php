<?php

namespace App\Models;

use App\Enums\GrantCredential;
use App\Enums\GrantKind;

/**
 * @property-read int $id
 * @property-read int $check_id
 * @property-read int $check_version
 * @property-read GrantKind $kind
 * @property-read string $lineage_id
 * @property-read string $token_hash
 * @property-read GrantCredential $credential
 * @property-read string $expires_at
 * @property-read string|null $redeemed_at
 * @property-read string|null $revoked_at
 * @property-read string|null $replay_until
 */
final class MemberGrant extends DomainRecord
{
    public $timestamps = false;

    protected $table = 'member_grants';

    protected $hidden = ['id', 'check_id', 'token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => GrantKind::class,
            'credential' => GrantCredential::class,
        ];
    }
}
