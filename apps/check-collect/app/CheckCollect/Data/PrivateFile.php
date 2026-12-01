<?php

namespace App\CheckCollect\Data;

/** An authorized file selection. Paths are internal, and acknowledgment bytes are returned verbatim. */
final readonly class PrivateFile
{
    public function __construct(
        public string $mime,
        public string $sha256,
        public ?string $path = null,
        public ?string $bytes = null,
    ) {}
}
