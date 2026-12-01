<?php

namespace App\CheckCollect;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ContractViolation extends HttpException implements ShouldntReport
{
    /** @param array<string, mixed>|null $snapshot */
    public function __construct(
        public readonly ContractError $error,
        public readonly ?array $snapshot,
        ?int $retryAfter = null,
    ) {
        parent::__construct(
            $error->status(),
            (string) __('check_collect.errors.' . $error->value),
            headers: $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
        );
    }

    public function render(Request $request): ?JsonResponse
    {
        if (!$request->routeIs('member.api.*') && !$request->expectsJson()) {
            return null;
        }

        $error = ['code' => $this->error->value, 'message' => $this->getMessage()];
        if ($this->snapshot !== null) {
            $error['snapshot'] = $this->snapshot;
        }

        return response()->json(
            ['error' => $error],
            $this->getStatusCode(),
            $this->getHeaders() + ['Cache-Control' => 'private, no-store'],
        );
    }
}
