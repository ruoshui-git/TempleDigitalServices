<?php

namespace App\Support;

use InvalidArgumentException;
use stdClass;

final readonly class IdempotencyOutcome
{
    private const array ERROR_STATUS = [
        'E-VALIDATION' => 422,
        'E-IMG-RESOLUTION' => 422,
        'E-ATTACHMENT-REQUIRED' => 422,
        'E-SIGNATURE' => 422,
        'E-STALE-REVISION' => 409,
        'E-STALE-SCREEN' => 409,
        'E-REVIEW-STALE' => 409,
        'E-REPORT-REVISION' => 409,
    ];

    /** @param list<string> $fields */
    private function __construct(
        public int $status,
        public ?string $resultType = null,
        public ?stdClass $reference = null,
        public ?string $errorCode = null,
        public array $fields = [],
    ) {}

    /**
     * Use a server-built locator for the action result, such as a report revision or
     * receipt reference. The wire DTO is rebuilt separately, regardless of its size.
     */
    public static function success(int $status, string $type, stdClass $reference): self
    {
        if ($status < 200 || $status >= 300 || preg_match('/\A[a-z][a-z0-9_]*\z/', $type) !== 1) {
            throw new InvalidArgumentException('Invalid idempotency success outcome.');
        }

        return new self($status, $type, $reference);
    }

    /** @param array<array-key, mixed> $fields Validated DTO field identifiers, without values or messages. */
    public static function error(string $code, array $fields = []): self
    {
        $status = self::ERROR_STATUS[$code] ?? null;
        if ($status === null || $status !== 422 && $fields !== [] || !array_is_list($fields)) {
            throw new InvalidArgumentException('Invalid idempotency error outcome.');
        }

        foreach ($fields as $field) {
            if (
                !is_string($field)
                || preg_match('/\A[a-z][a-z0-9_]*(?:\.(?:[a-z][a-z0-9_]*|[0-9]+))*\z/', $field) !== 1
            ) {
                throw new InvalidArgumentException('Invalid idempotency validation field.');
            }
        }

        return new self($status, errorCode: $code, fields: $fields);
    }

    public function isSuccess(): bool
    {
        return $this->resultType !== null;
    }
}
