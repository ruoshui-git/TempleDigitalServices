<?php

namespace App\Support;

final readonly class IdempotencyReservation
{
    /** @param array<string, mixed>|null $response */
    public function __construct(
        public int $id,
        public ?array $response = null,
    ) {}
}
