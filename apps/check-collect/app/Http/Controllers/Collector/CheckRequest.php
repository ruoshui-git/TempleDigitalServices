<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\Data\Input;
use App\Policies\CheckCollectPolicy;
use Illuminate\Http\Request;

final class CheckRequest
{
    public static function authorizedId(Request $request, string $id): string
    {
        $id = CheckController::scopeId($id);
        CheckCollectPolicy::check($request->user(), $id);

        return $id;
    }

    public static function decimal(mixed $value, string $field): int
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,15}\z/', $value) !== 1) {
            Input::invalid($field);
        }

        return Input::integer((int) $value, $field);
    }

    public static function rememberPage(Request $request): void
    {
        // Inertia GETs do not update Laravel's redirect-back URL. Staff pages use no-referrer.
        $request->session()->setPreviousUrl($request->fullUrl());
    }

    public static function memberOrigin(Request $request): string
    {
        $fallback = (string) config('app.url');
        $origins = array_filter(array_map(trim(...), explode(',', (string) config('tds.member_origins'))));
        $host = $request->getHost();
        $demo = (bool) config('tds.demo');
        foreach ($origins as $origin) {
            if (
                parse_url($origin, PHP_URL_HOST) === $host
                && parse_url($origin, PHP_URL_SCHEME) === ($demo ? 'http' : 'https')
            ) {
                return $origin;
            }
        }
        foreach ($origins as $origin) {
            if (parse_url($origin, PHP_URL_SCHEME) === 'https') {
                return $origin;
            }
        }

        return rtrim($fallback, '/');
    }
}
