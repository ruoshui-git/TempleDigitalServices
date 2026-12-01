<?php

namespace App\CheckCollect\Services;

use App\Support\Tx;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;

final class PrivateAssets
{
    public static function store(string $kind, #[SensitiveParameter] string $bytes): string
    {
        $extension = match ($kind) {
            'images' => 'jpg',
            'signatures' => 'png',
            default => throw new RuntimeException('Invalid private asset kind.'),
        };
        $path = $kind . '/' . Str::uuid() . '/' . hash('sha256', $bytes) . '.' . $extension;
        if (!Storage::disk('local')->put($path, $bytes, 'private')) {
            throw new RuntimeException('Unable to write private asset.');
        }

        return $path;
    }

    /**
     * @template T
     * @param Closure(string): T $commit
     * @return T
     */
    public static function publish(string $kind, #[SensitiveParameter] string $bytes, Closure $commit): mixed
    {
        $path = self::store($kind, $bytes);
        try {
            return Tx::write(static fn() => $commit($path));
        } finally {
            self::deleteUnreferenced([$path]);
        }
    }

    /** @param list<string> $paths */
    public static function deleteUnreferenced(array $paths, bool $orphanScan = false): void
    {
        if ($paths === []) {
            return;
        }

        Tx::write(static function () use ($paths, $orphanScan): void {
            $disk = Storage::disk('local');
            $cutoff = now()->subHours(24)->getTimestamp();
            $liveAttempts = $orphanScan ? self::liveAttempts() : [];
            foreach (array_unique($paths) as $path) {
                if (!self::safePath($path) || self::referenced($path) || !$disk->exists($path)) {
                    continue;
                }
                if (
                    $orphanScan
                    && (
                        $disk->lastModified($path) > $cutoff
                        || in_array(substr(explode('/', $path)[1], 0, 16), $liveAttempts, true)
                        || RenderActivity::active($disk->path($path))
                    )
                ) {
                    continue;
                }
                $disk->delete($path);
            }
        });
    }

    private static function safePath(string $path): bool
    {
        return (
            preg_match('~\A(?:images|signatures|pdf)/[A-Za-z0-9_./-]+\z~', $path) === 1
            && !array_intersect(explode('/', $path), ['', '.', '..'])
        );
    }

    private static function referenced(string $path): bool
    {
        return (
            DB::table('check_images')->where('path', $path)->exists()
            || DB::table('evidence')->where('signature_path', $path)->exists()
            || DB::table('batch_reports')->where('pdf_path', $path)->exists()
        );
    }

    /** @return list<string> */
    private static function liveAttempts(): array
    {
        return DB::table('idempotency_keys')
            ->whereNull('response')
            ->where('locked_until', '>', now()->getTimestamp())
            ->where('expires_at', '>', now()->getTimestamp())
            ->pluck('owner_token')
            ->map(static fn(#[SensitiveParameter] string $token) => substr(hash('sha256', $token), 0, 16))
            ->values()
            ->all();
    }
}
