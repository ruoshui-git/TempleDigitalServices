<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final class PdfPublisher
{
    /**
     * The caller owns the conditional revision check, artifact reference, transition,
     * audit event and idempotency result. Throw inside the callback to reject publication.
     *
     * @template T
     *
     * @param Closure(string): void $render Receives an absolute private staging path.
     * @param Closure(string, string): T $commit Receives the local disk path and SHA-256.
     *
     * @return T
     */
    public function publish(string $publicId, Closure $render, Closure $commit): mixed
    {
        if (!Str::isUlid($publicId)) {
            throw new InvalidArgumentException('A PDF publication requires a public ULID.');
        }

        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Publish PDFs outside an existing write transaction.');
        }

        // Each attempt owns its own directory, even if two PDFs have identical bytes.
        $directory = 'pdf/' . Str::uuid() . '/' . $publicId;
        $disk = Storage::disk('local');
        $absoluteDirectory = $disk->path($directory);
        File::ensureDirectoryExists($absoluteDirectory, 0o700);
        $staging = $disk->path($directory . '/pending.pdf');

        $committed = false;
        try {
            $render($staging);

            if (!is_file($staging) || file_get_contents($staging, length: 5) !== '%PDF-') {
                throw new RuntimeException('PDF rendering did not produce a PDF.');
            }

            $hash = hash_file('sha256', $staging);
            if ($hash === false) {
                throw new RuntimeException('Could not hash PDF artifact.');
            }

            $path = $directory . '/' . $hash . '.pdf';
            if (!File::move($staging, $disk->path($path))) {
                throw new RuntimeException('Could not finalize PDF artifact.');
            }

            return Tx::write(static function () use ($commit, $path, $hash, &$committed): mixed {
                DB::afterCommit(static function () use (&$committed): void {
                    $committed = true;
                });

                return $commit($path, $hash);
            });
        } catch (Throwable $exception) {
            if (!$committed) {
                File::deleteDirectory(dirname($absoluteDirectory));
            }

            throw $exception;
        }
    }
}
