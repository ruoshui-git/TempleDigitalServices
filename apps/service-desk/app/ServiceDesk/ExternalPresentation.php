<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use stdClass;

// @mago-expect lint:cyclomatic-complexity
final class ExternalPresentation
{
    public const string LIVE_KEY = 'chmeetings-test';
    public const string LIVE_ORIGIN = 'https://app.chmeetings.com';
    public const string MOCK_KEY = 'mock-form';
    public const string MOCK_PATH = '/mock-form';

    public static function payload(stdClass $payload): stdClass
    {
        $app = self::active($payload->app_key);
        self::destination($app);

        return (object) [
            'app_key' => $app->key,
            'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
            'mode' => $app->mode,
            'banner' => $app->key === self::LIVE_KEY
                ? ['zh' => __('desk.external_demo', locale: 'zh_CN'), 'en' => __('desk.external_demo', locale: 'en')]
                : null,
        ];
    }

    public static function active(string $key): ExternalApp
    {
        $app = ExternalApp::query()->find($key);
        if ($app === null || $app->status !== 'active') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return $app;
    }

    public static function destination(ExternalApp $app): string
    {
        [$url, $origin] = self::address($app);
        if (
            $url === null
            || $origin === null
            || ExternalOrigins::origin($url) !== $origin
            || !in_array($origin, ExternalOrigins::frameOrigins(), true)
            || !self::eligible($app, $url, $origin)
        ) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return $url;
    }

    public static function liveConfigured(): bool
    {
        $url = config('tds.chmeetings_url');
        return is_string($url) && ExternalOrigins::origin($url) === self::LIVE_ORIGIN && self::livePath($url);
    }

    public static function liveAvailable(): bool
    {
        return self::liveConfigured() && in_array(self::LIVE_ORIGIN, ExternalOrigins::frameOrigins(), true);
    }

    /** @return array{?string, ?string} */
    private static function address(ExternalApp $app): array
    {
        if ($app->key === self::LIVE_KEY) {
            $configured = config('tds.chmeetings_url');

            return [is_string($configured) ? $configured : null, self::LIVE_ORIGIN];
        }
        if ($app->key === self::MOCK_KEY && $app->url === null && config('tds.demo')) {
            $origin = config('tds.mock_form_origin');

            return is_string($origin) ? [$origin . self::MOCK_PATH, $origin] : [null, null];
        }

        return [$app->url, $app->origin];
    }

    private static function eligible(ExternalApp $app, #[\SensitiveParameter] string $url, string $origin): bool
    {
        return match ($app->key) {
            self::LIVE_KEY => $app->mode === 'iframe' && self::livePath($url),
            self::MOCK_KEY => !self::usesLiveHost($origin)
                && (str_starts_with($origin, 'https://') || $origin === config('tds.mock_form_origin')),
            default => !self::usesLiveHost($origin) && str_starts_with($origin, 'https://'),
        };
    }

    private static function livePath(#[\SensitiveParameter] string $url): bool
    {
        return preg_match('~\A/[^/]+/forms/[^/]+/?\z~', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    private static function usesLiveHost(string $origin): bool
    {
        return parse_url($origin, PHP_URL_HOST) === parse_url(self::LIVE_ORIGIN, PHP_URL_HOST);
    }
}
