<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\JsonInput;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use stdClass;

final class BatchRequest
{
    public static function json(Request $request): stdClass
    {
        // These actions always use the JSON error and validation envelopes.
        $request->headers->set('Accept', 'application/json');
        if (!$request->isJson()) {
            throw new HttpResponseException(response()->json(
                [
                    'error' => ['code' => 'E-MEDIA', 'message' => __('batches.media')],
                ],
                415,
                ['Cache-Control' => ReportResponse::CACHE],
            ));
        }

        $data = JsonInput::parse($request->getContent());
        if (!$data instanceof stdClass) {
            Input::invalid('body');
        }

        return $data;
    }

    public static function id(string $value): string
    {
        if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $value) !== 1) {
            ContractError::Scope->fail();
        }

        return $value;
    }

    public static function revision(string $value): int
    {
        if (preg_match('/\A[1-9][0-9]{0,15}\z/', $value) !== 1 || (int) $value > 9_007_199_254_740_991) {
            ContractError::Scope->fail();
        }

        return (int) $value;
    }

    public static function pageRevision(Request $request): ?int
    {
        $query = $request->query();
        if (array_diff(array_keys($query), ['revision']) !== []) {
            Input::invalid('query');
        }
        if ($query === []) {
            return null;
        }
        if (!is_string($query['revision'])) {
            Input::invalid('revision');
        }

        return self::revision($query['revision']);
    }
}
