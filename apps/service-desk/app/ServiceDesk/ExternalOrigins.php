<?php

namespace App\ServiceDesk;

// URL normalization and CSP share all origin boundary checks.
// @mago-expect lint:cyclomatic-complexity
final class ExternalOrigins
{
    /** @return list<string> */
    public static function frameOrigins(): array
    {
        $kioskOrigins = [
            ...self::configured('tds.kiosk_origins'),
            self::origin((string) config('app.url')),
            self::origin(request()->getSchemeAndHttpHost()),
        ];

        return array_values(array_filter(
            array_diff(self::configured('tds.frame_origins'), $kioskOrigins),
            static fn(string $origin): bool => (
                str_starts_with($origin, 'https://')
                || $origin === config('tds.mock_form_origin')
            ),
        ));
    }

    /** @return list<string> */
    private static function configured(string $key): array
    {
        $origins = array_map(trim(...), explode(',', (string) config($key)));

        return array_values(array_unique(array_filter(
            $origins,
            static fn(string $value): bool => self::origin($value) === $value,
        )));
    }

    // Reject browser-specific numeric host spellings and ambiguous URL syntax.
    public static function origin(#[\SensitiveParameter] string $url): ?string
    {
        if (
            strlen($url) > 2048
            || str_contains($url, '\\')
            || preg_match('/[^\x21-\x7e]/', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        if (
            !in_array($scheme, ['http', 'https'], true)
            || str_ends_with($host, '.')
            || preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D', $host) === 1
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('fragment', $parts)
            || $port === 0
        ) {
            return null;
        }

        if (str_starts_with($host, '[')) {
            $packed = inet_pton(substr($host, 1, -1));
            if ($packed === false) {
                return null;
            }
            $host = '[' . inet_ntop($packed) . ']';
        }

        return (
            $scheme . '://' . $host . ($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port)
        );
    }
}
