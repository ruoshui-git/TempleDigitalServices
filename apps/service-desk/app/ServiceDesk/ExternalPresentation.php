<?php

namespace App\ServiceDesk;

use App\Models\ExternalApp;
use stdClass;

// The shared policy covers the effective address, availability and launch validation.
// @mago-expect lint:cyclomatic-complexity
final class ExternalPresentation
{
    public const string RETIRED_KEY = 'chmeetings-test';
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
            'banner' => self::viewOnly($app)
                ? ['zh' => __('desk.external_demo', locale: 'zh_CN'), 'en' => __('desk.external_demo', locale: 'en')]
                : null,
        ];
    }

    public static function active(string $key): ExternalApp
    {
        $app = ExternalApp::query()->where('key', '<>', self::RETIRED_KEY)->find($key);
        if ($app?->status !== 'active') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return $app;
    }

    public static function destination(ExternalApp $app): string
    {
        [$url] = self::address($app);
        if ($url === null || self::availability($app) !== 'ready') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        return $url;
    }

    public static function availability(ExternalApp $app): string
    {
        [$url, $origin] = self::address($app);
        if ($url === null) {
            return 'no_link';
        }
        if (
            $app->key === self::RETIRED_KEY
            || $app->mode !== 'iframe'
            || $origin === null
            || ExternalOrigins::origin($url) !== $origin
            || !ExternalOrigins::frameable($origin)
        ) {
            return 'not_allowed';
        }

        return $app->status === 'active' ? 'ready' : 'off';
    }

    public static function viewOnly(ExternalApp $app): bool
    {
        return ExternalOrigins::isChMeetings(self::address($app)[1]);
    }

    /** @return array{?string, ?string} */
    public static function address(ExternalApp $app): array
    {
        if ($app->key === self::MOCK_KEY && $app->url === null && config('tds.demo')) {
            $origin = config('tds.mock_form_origin');

            return is_string($origin) && trim($origin) !== '' ? [$origin . self::MOCK_PATH, $origin] : [null, null];
        }

        return [$app->url, $app->origin];
    }
}
