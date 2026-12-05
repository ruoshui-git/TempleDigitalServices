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

        $mock = config('tds.mock_form_origin');
        $configured = self::configured('tds.frame_origins');
        if (is_string($mock) && self::origin($mock) === $mock) {
            $configured[] = $mock;
        }

        return array_values(array_filter(
            array_diff(array_unique($configured), $kioskOrigins),
            static fn(string $origin): bool => (
                str_starts_with($origin, 'https://')
                || $origin === config('tds.mock_form_origin')
            ),
        ));
    }

    public static function isChMeetings(?string $origin): bool
    {
        return $origin !== null && preg_match('~\Ahttps://(?:[a-z0-9-]+\.)*chmeetings\.com\z~', $origin) === 1;
    }

    public static function hasChMeetingsReference(#[\SensitiveParameter] string $copy): bool
    {
        $hostCharacter = '[\p{L}\p{M}\p{N}_.%\x{3002}\x{ff0e}\x{ff61}-]';
        // A plain domain mention is allowed. Look for HTTP URLs or bare hosts with a path, query or fragment.
        // A URL's userinfo is checked too, so a ChMeetings name cannot hide in front of another host.
        preg_match_all(
            "~https?://(?:([^\s/?#@]*)@)?({$hostCharacter}+)|(?<!{$hostCharacter})({$hostCharacter}+)(?::[0-9]+)?(?=[/?#])~iu",
            $copy,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        $candidates = [];
        foreach ($matches as $match) {
            if (isset($match[1])) {
                $candidates[] = explode(':', $match[1], 2)[0];
            }
            $candidates[] = $match[2] ?? $match[3];
        }
        foreach ($candidates as $candidate) {
            $host = strtolower(strtr(rawurldecode($candidate), ['。' => '.', '．' => '.', '｡' => '.']));
            if (function_exists('idn_to_ascii')) {
                $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                $host = $ascii === false ? $host : $ascii;
            }
            $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
            if (self::isChMeetings('https://' . $host)) {
                return true;
            }
        }

        return false;
    }

    public static function frameable(string $origin): bool
    {
        return self::isChMeetings($origin) || in_array($origin, self::frameOrigins(), true);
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
