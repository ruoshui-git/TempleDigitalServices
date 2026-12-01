<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use stdClass;

// @mago-expect lint:cyclomatic-complexity
final class ExternalPresentation
{
    public static function payload(stdClass $payload): stdClass
    {
        $app = ExternalApp::query()->find($payload->app_key);
        if ($app === null || $app->status !== 'active') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        $live = $app->key === 'chmeetings-test';
        $url = $live ? config('tds.chmeetings_url') : $app->url;
        $origin = $live ? 'https://app.chmeetings.com' : $app->origin;
        $allowlist = array_map(trim(...), explode(',', (string) config('tds.frame_origins')));
        if (
            !is_string($url)
            || !in_array($origin, $allowlist, true)
            || self::origin($url) !== $origin
            || !str_starts_with((string) $origin, 'https://')
            && ($app->key !== 'mock-form' || $origin !== config('tds.mock_form_origin'))
        ) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return (object) [
            'app_key' => $app->key,
            'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
            'mode' => $app->mode,
            'banner' => $live
                ? ['zh' => __('desk.external_demo', locale: 'zh_CN'), 'en' => __('desk.external_demo', locale: 'en')]
                : null,
        ];
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (
            strlen($url) > 2048
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || ($parts['scheme'] ?? null) === null
            || ($parts['host'] ?? null) === null
            || ($parts['user'] ?? null) !== null
            || ($parts['fragment'] ?? null) !== null
            || str_contains($url, '\\')
            || preg_match('/[^\x21-\x7e]/', $url) === 1
        ) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;

        return (
            $scheme
            . '://'
            . strtolower($parts['host'])
            . (
                $port === null || $scheme === 'https' && $port === 443 || $scheme === 'http' && $port === 80
                    ? ''
                    : ':' . $port
            )
        );
    }
}
