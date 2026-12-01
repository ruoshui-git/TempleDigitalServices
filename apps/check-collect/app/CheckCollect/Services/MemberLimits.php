<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;

final class MemberLimits
{
    public const int JSON_BYTES = 1_048_576;
    public const int MULTIPART_BYTES = 9 * 1_048_576;
    private const string PREFIX = 'tds-cc-member:';

    public static function request(string $kind, string $ip): void
    {
        Tx::write(static function () use ($kind, $ip): void {
            [$limit, $seconds] = $kind === 'start' ? [10, 3600] : [60, 60];
            self::consume($kind . ':' . hash_hmac('sha256', $ip, (string) config('app.key')), $limit, $seconds);
        });
    }

    /** Called under the draft creation lock; failed creations do not consume location quota. */
    public static function location(int $id): void
    {
        self::consume('location:' . $id, 200, 86_400);
    }

    /** Reuse the app's database cache table; all member counters use the same write lock. */
    private static function consume(string $scope, int $limit, int $seconds): void
    {
        $now = now()->getTimestamp();
        $cache = DB::table('cache');
        (clone $cache)
            ->where('expiration', '<=', $now)
            ->where('key', 'like', self::PREFIX . '%')
            ->delete();
        $key = self::PREFIX . $scope;
        $counter = (clone $cache)->where('key', $key)->first(['value', 'expiration']);
        $hits = (int) ($counter->value ?? 0);
        $expiration = (int) ($counter->expiration ?? ($now + $seconds));
        if ($hits >= $limit) {
            ContractError::Rate->fail(retryAfter: $expiration - $now);
        }
        $cache->upsert(['key' => $key, 'value' => (string) ($hits + 1), 'expiration' => $expiration], ['key']);
    }
}
