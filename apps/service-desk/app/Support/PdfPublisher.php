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
        return $this->publishAttempt($publicId, $render, $commit);
    }

    /**
     * @param Closure(string): void $render
     * @param Closure(string, string): IdempotencyOutcome $commit
     */
    public function publishIdempotent(
        IdempotencyReservation $reservation,
        string $publicId,
        Closure $render,
        Closure $commit,
    ): IdempotencyOutcome {
        if (DB::transactionLevel() !== 0 || $reservation->ownerToken === null) {
            throw new LogicException('PDF publication requires an owned reservation outside the write transaction.');
        }

        try {
            return $this->publishAttempt(
                $publicId,
                $render,
                static fn(string $path, string $hash) => Idempotency::inMutation($reservation, static fn() => $commit(
                    $path,
                    $hash,
                )),
                static fn(IdempotencyOutcome $outcome) => $outcome->isSuccess(),
                // The digest prefix lets the orphan scan identify a live lease.
                substr(hash('sha256', $reservation->ownerToken), 0, 16),
            );
        } catch (Throwable $error) {
            Idempotency::release($reservation);
            throw $error;
        }
    }

    /**
     * @template T
     * @param Closure(string): void $render
     * @param Closure(string, string): T $commit
     * @param (Closure(T): bool)|null $keepArtifact
     * @return T
     */
    private function publishAttempt(
        string $publicId,
        Closure $render,
        Closure $commit,
        ?Closure $keepArtifact = null,
        ?string $leaseHash = null,
    ): mixed {
        if (!Str::isUlid($publicId)) {
            throw new InvalidArgumentException('A PDF publication requires a public ULID.');
        }

        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Publish PDFs outside an existing write transaction.');
        }

        // Keep the directory component at 36 characters for Windows paths.
        $attempt = $leaseHash === null ? (string) Str::uuid() : $leaseHash . '-' . Str::random(19);
        $directory = 'pdf/' . $attempt . '/' . $publicId;
        $disk = Storage::disk('local');
        $absoluteDirectory = $disk->path($directory);
        $staging = $disk->path($directory . '/pending.pdf');
        $attemptDirectory = dirname($absoluteDirectory);
        File::ensureDirectoryExists(dirname($attemptDirectory), 0o700);
        if (!File::makeDirectory($attemptDirectory, 0o700, force: true)) {
            throw new RuntimeException('Could not create a private PDF attempt directory.');
        }

        $lock = null;
        $marker = $absoluteDirectory . '/' . PdfAttemptLock::FILE;
        $published = false;
        try {
            File::ensureDirectoryExists($absoluteDirectory, 0o700);
            $lock = PdfAttemptLock::acquire($marker);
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

            return Tx::write(static fn() => $commit($path, $hash), static function (mixed $result) use (
                $keepArtifact,
                &$published,
            ): void {
                $published = $keepArtifact === null || $keepArtifact($result);
            });
        } finally {
            if ($lock !== null) {
                fclose($lock);
                File::delete($marker);
            }
            if (!$published) {
                File::deleteDirectory($attemptDirectory);
            }
        }
    }
}
