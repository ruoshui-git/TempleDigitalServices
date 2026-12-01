<?php

namespace App\Http\Member;

use LogicException;

final class MemberOrigin
{
    /** @return list<string> */
    public static function allowed(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', (string) config('tds.member_origins')))));
    }

    public static function forLink(): string
    {
        $origin = (string) config('tds.member_origin');
        $allowed = self::allowed();
        $demo = (bool) config('tds.demo');
        if ($origin === '' && app()->environment(['local', 'testing'])) {
            // Standalone local runs can use their allowlisted loopback listener.
            $scheme = $demo ? 'http' : 'https';
            foreach ($allowed as $candidate) {
                if (preg_match('~\A' . $scheme . '://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?\z~', $candidate)) {
                    return $candidate;
                }
            }
        }
        if (
            !in_array($origin, $allowed, true)
            || preg_match('~\Ahttps?://[^/?#@\s]+\z~', $origin) !== 1
            || filter_var($origin, FILTER_VALIDATE_URL) === false
            || !$demo && !str_starts_with($origin, 'https://')
        ) {
            throw new LogicException('Configure an allowlisted member link origin.');
        }

        return $origin;
    }
}
