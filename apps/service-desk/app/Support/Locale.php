<?php

namespace App\Support;

enum Locale: string
{
    case Chinese = 'zh-CN';
    case English = 'en';

    public const string COOKIE = 'tds_sd_locale';

    public function laravel(): string
    {
        return match ($this) {
            self::Chinese => 'zh_CN',
            self::English => 'en',
        };
    }
}
