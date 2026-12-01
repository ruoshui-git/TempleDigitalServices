<?php

namespace App\Support;

use Closure;
use SensitiveParameter;

/**
 * @phpstan-type Scope array{principal_type: string, principal_id: string, action: string, resource_public_id: string, scope_version?: int}
 * @phpstan-type ScopedIdentity array{principal_type: string, principal_id: string, action: string, resource_public_id: string, scope_version: int}
 */
final readonly class IdempotencyReservation
{
    /**
     * @param ScopedIdentity $scope
     * @param Closure(bool, ScopedIdentity): (IdempotencyAccess|null) $authorize
     */
    public function __construct(
        public int $id,
        public array $scope,
        #[SensitiveParameter]
        public ?string $ownerToken,
        public Closure $authorize,
        public ?IdempotencyOutcome $outcome = null,
    ) {}
}
