<?php

namespace App\Http\Member;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Credential;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\JsonInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Cookie;

final class MemberHttp
{
    public const string COOKIE = 'tds_cc_member';

    public static function token(Request $request): string
    {
        $value = $request->cookies->get(self::COOKIE);

        return is_string($value) ? $value : ContractError::Scope->fail();
    }

    public static function cookie(Request $request, Credential $credential): Cookie
    {
        return new Cookie(
            name: self::COOKIE,
            value: $credential->token(),
            expire: new DateTimeImmutable($credential->expiresAt, new DateTimeZone('UTC')),
            path: '/s/',
            secure: $request->isSecure(),
            httpOnly: true,
            raw: true,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }

    public static function json(Request $request): stdClass
    {
        $data = JsonInput::parse($request->getContent());

        return $data instanceof stdClass ? $data : Input::invalid('body');
    }

    public static function emptyBody(Request $request): void
    {
        if ($request->getContent() !== '') {
            Input::object(self::json($request), []);
        }
    }
}
