<?php

namespace App\ServiceDesk;

use App\Support\Tx;
use Illuminate\Support\Facades\DB;

final class PairingAttempts
{
    /** Record one attempt and return the retry delay when the window is exhausted. */
    public static function record(string $ip): ?int
    {
        return Tx::write(static function () use ($ip): ?int {
            $now = now()->getTimestamp();
            $attempt = DB::selectOne(
                <<<'SQL'
                    INSERT INTO pairing_attempts (key, hits, expires_at)
                    VALUES (:key, 1, :expiry)
                    ON CONFLICT(key) DO UPDATE SET
                        hits = CASE WHEN expires_at <= :now THEN 1 ELSE hits + 1 END,
                        expires_at = CASE WHEN expires_at <= :now THEN excluded.expires_at ELSE expires_at END
                    RETURNING hits, expires_at
                    SQL,
                ['key' => hash('sha256', $ip), 'expiry' => $now + 60, 'now' => $now],
            );

            return $attempt->hits > 5 ? (int) $attempt->expires_at - $now : null;
        });
    }
}
