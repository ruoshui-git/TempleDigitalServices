<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class IdempotencyException extends HttpException
{
    private function __construct(
        int $status,
        public readonly string $errorCode,
        string $message,
        bool $retry = false,
    ) {
        parent::__construct($status, $message, headers: $retry ? ['Retry-After' => '1'] : []);
    }

    public static function pending(): self
    {
        return new self(409, 'E-IDEMP-PENDING', __('idempotency.pending'), retry: true);
    }

    public static function mismatch(): self
    {
        return new self(422, 'E-IDEMP-MISMATCH', __('idempotency.mismatch'));
    }

    public static function scope(): self
    {
        return new self(404, 'E-SCOPE', __('idempotency.scope'));
    }

    public function render(): JsonResponse
    {
        return response()->json(
            [
                'error' => ['code' => $this->errorCode, 'message' => $this->getMessage()],
            ],
            $this->getStatusCode(),
            $this->getHeaders() + ['Cache-Control' => 'no-store'],
        );
    }
}
