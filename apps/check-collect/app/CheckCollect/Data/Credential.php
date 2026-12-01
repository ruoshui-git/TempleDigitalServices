<?php

namespace App\CheckCollect\Data;

use SensitiveParameter;

final readonly class Credential
{
    public function __construct(
        #[SensitiveParameter]
        private string $token,
        public string $expiresAt,
        public string $lineage,
    ) {}

    public function token(): string
    {
        return $this->token;
    }
}
