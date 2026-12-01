<?php

namespace App\CheckCollect\Data;

use App\Support\CanonicalJson;
use JsonSerializable;

final readonly class CanonicalDocument implements JsonSerializable
{
    public string $bytes;
    public string $sha256;

    /** @param array<string, mixed> $value */
    public function __construct(
        private array $value,
    ) {
        $this->bytes = CanonicalJson::encode($value);
        $this->sha256 = hash('sha256', $this->bytes);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->value;
    }
}
