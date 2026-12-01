<?php

namespace App\ServiceDesk;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeskError extends HttpException
{
    /** @param array<string, mixed>|null $snapshot */
    public function __construct(
        public readonly string $codeName,
        ?array $snapshot = null,
    ) {
        $this->snapshot = $snapshot;
        parent::__construct(
            match ($codeName) {
                'E-AUTH' => 401,
                'E-CAPABILITY' => 403,
                'E-SCOPE' => 404,
                'E-CSRF' => 419,
                'E-PAIR-CODE', 'E-SIGNATURE' => 422,
                'E-MEDIA' => 415,
                'E-RANGE' => 416,
                'E-RATE' => 429,
                'E-BUSY' => 503,
                'E-UNEXPECTED' => 500,
                default => 409,
            },
            __('desk.errors.' . $codeName),
            headers: $codeName === 'E-BUSY' ? ['Retry-After' => '1'] : [],
        );
    }

    /** @var array<string, mixed>|null */
    private readonly ?array $snapshot;

    public function render(): JsonResponse
    {
        $error = ['code' => $this->codeName, 'message' => $this->getMessage()];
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
