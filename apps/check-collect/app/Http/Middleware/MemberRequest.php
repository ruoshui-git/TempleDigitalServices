<?php

namespace App\Http\Middleware;

use App\CheckCollect\ContractError;
use App\CheckCollect\Services\MemberLimits;
use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MemberRequest
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = self::locale($request);
        app()->setLocale($locale->laravel());

        $ip = $request->ip() ?? '';
        if ($request->isMethodSafe()) {
            MemberLimits::request('read', $ip);

            return self::headers($next($request));
        }

        $this->checkWrite($request);
        MemberLimits::request($request->routeIs('member.api.start', 'member.api.replacement') ? 'start' : 'write', $ip);

        return self::headers($next($request));
    }

    public static function locale(Request $request): Locale
    {
        return $request->routeIs('member.api.*') && $request->header('Accept-Language') === 'en'
            ? Locale::English
            : Locale::Chinese;
    }

    public static function headers(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function checkWrite(Request $request): void
    {
        $origin = $request->headers->all('Origin');
        $allowed = array_filter(array_map(trim(...), explode(',', (string) config('tds.member_origins'))));
        if (
            count($origin) !== 1
            || !in_array($origin[0], $allowed, true)
            || $request->headers->all('X-TDS-Client') !== ['1']
        ) {
            ContractError::Origin->fail();
        }

        $multipart = $request->routeIs('member.api.upload');
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
        if ($type !== ($multipart ? 'multipart/form-data' : 'application/json')) {
            ContractError::Media->fail();
        }

        $limit = $multipart ? MemberLimits::MULTIPART_BYTES : MemberLimits::JSON_BYTES;
        $length = (int) $request->server('CONTENT_LENGTH');
        // PHP consumes multipart bytes before Laravel runs. Require a bounded body for it.
        if ($length > $limit || ($multipart ? $length < 1 : strlen($request->getContent()) > $limit)) {
            ContractError::ImageSize->fail();
        }
    }
}
