<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use stdClass;

// @mago-expect lint:cyclomatic-complexity
final class ExternalPresentation
{
    public const string LIVE_KEY = 'chmeetings-test';
    private const string LIVE_DOMAIN = 'chmeetings.com';
    private const string TENANT_LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    // Identifiers are plain tokens: no dots, percent-encoding, slashes or backslashes that could re-target the path.
    private const string FORM_ID = '[A-Za-z0-9_-]{1,64}';
    public const string MOCK_KEY = 'mock-form';
    public const string MOCK_PATH = '/mock-form';

    public static function payload(stdClass $payload): stdClass
    {
        $app = self::active($payload->app_key);
        self::destination($app);

        return (object) [
            'app_key' => $app->key,
            'names' => ['zh' => $app->name_zh, 'en' => $app->name_en],
            'mode' => 'iframe',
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
            $app->mode !== 'iframe'
            || $url === null
            || $origin === null
            || ExternalOrigins::origin($url) !== $origin
            || !in_array($origin, ExternalOrigins::frameOrigins(), true)
            || !self::eligible($app, $origin)
        ) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return $url;
    }

    public static function liveConfigured(): bool
    {
        return self::liveAddress()[1] !== null;
    }

    public static function liveAvailable(): bool
    {
        [, $origin] = self::liveAddress();

        return $origin !== null && in_array($origin, ExternalOrigins::frameOrigins(), true);
    }

    /** @return array{?string, ?string} */
    private static function address(ExternalApp $app): array
    {
        if ($app->key === self::LIVE_KEY) {
            return self::liveAddress();
        }
        if ($app->key === self::MOCK_KEY && $app->url === null && config('tds.demo')) {
            $origin = config('tds.mock_form_origin');

            return is_string($origin) ? [$origin . self::MOCK_PATH, $origin] : [null, null];
        }

        return [$app->url, $app->origin];
    }

    private static function eligible(ExternalApp $app, string $origin): bool
    {
        return match ($app->key) {
            self::LIVE_KEY => true,
            self::MOCK_KEY => !self::usesLiveHost($origin)
                && (str_starts_with($origin, 'https://') || $origin === config('tds.mock_form_origin')),
            default => !self::usesLiveHost($origin) && str_starts_with($origin, 'https://'),
        };
    }

    /** @return array{?string, ?string} */
    private static function liveAddress(): array
    {
        $url = config('tds.chmeetings_url');
        if (!is_string($url) || ($origin = ExternalOrigins::origin($url)) === null) {
            return [null, null];
        }

        $id = self::FORM_ID;
        $member = 'app\.chmeetings\.com(?::443)?/' . $id;
        $tenant = '(?!(?:app|www)\.)' . self::TENANT_LABEL . '\.chmeetings\.com(?::443)?';
        if (preg_match("~\Ahttps://(?:$member|$tenant)/forms/$id/?\z~", $url) !== 1) {
            return [null, null];
        }

        return [$url, $origin];
    }

    private static function usesLiveHost(string $origin): bool
    {
        $host = (string) parse_url($origin, PHP_URL_HOST);

        return $host === self::LIVE_DOMAIN || str_ends_with($host, '.' . self::LIVE_DOMAIN);
    }
}
