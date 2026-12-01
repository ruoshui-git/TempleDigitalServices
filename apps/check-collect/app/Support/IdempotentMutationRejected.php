<?php

namespace App\Support;

use RuntimeException;

/** @internal */
final class IdempotentMutationRejected extends RuntimeException
{
    public function __construct(
        public readonly IdempotencyOutcome $outcome,
    ) {
        parent::__construct('The idempotent mutation returned a cacheable failure.');
    }
}
