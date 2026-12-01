<?php

namespace App\ServiceDesk;

use App\Support\PdfAttemptLock;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SensitiveParameter;

// Filesystem age, active publication, and database references are independent deletion guards.
// @mago-expect lint:cyclomatic-complexity
final class AgreementArtifactPurge
{
    public static function run(): int
    {
        $root = realpath(Storage::disk('local')->path(''));
        if ($root === false) {
            return 0;
        }

        $cutoff = now()->getTimestamp() - 86_400;
        $deleted = 0;
        foreach (AgreementArtifactPaths::directories($root) as $relative => $leasePrefix) {
            $directory = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $names = AgreementArtifactPaths::agedFiles($directory, $cutoff);
            if ($names !== []) {
                $deleted += Tx::write(
                    static fn() => self::purgeLocked($directory, $relative, $leasePrefix, $names, $cutoff),
                );
            }
        }

        return $deleted;
    }

    /** @param list<string> $files */
    private static function purgeLocked(
        string $directory,
        string $relative,
        ?string $leasePrefix,
        array $files,
        int $cutoff,
    ): int {
        clearstatcache(true);
        if (
            !AgreementArtifactPaths::isDirectory($directory)
            || PdfAttemptLock::active($directory . DIRECTORY_SEPARATOR . PdfAttemptLock::FILE)
            || $leasePrefix !== null && self::hasLiveLease($leasePrefix)
        ) {
            return 0;
        }

        $deleted = 0;
        foreach ($files as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if (!AgreementArtifactPaths::isAgedFile($path, $cutoff) || self::referenced($relative, $name)) {
                continue;
            }
            if (!File::delete($path)) {
                if (is_file($path)) {
                    throw new RuntimeException('Could not remove a private agreement artifact.');
                }
                continue;
            }
            $deleted++;
        }

        return $deleted;
    }

    private static function referenced(string $directory, string $name): bool
    {
        $path = $directory . '/' . $name;
        // Path components contain no LIKE wildcards. Case-insensitive comparisons also protect Windows paths.
        $documents = DB::table('agreement_documents');

        return (
            $documents->whereLike('reviewed_pdf_path', $path)->orWhereLike('signed_pdf_path', $path)->exists()
            || $name === 'certificate.json'
            && DB::table('agreement_documents')->whereLike('signed_pdf_path', $directory . '/%')->exists()
            || DB::table('signatures')->whereLike('image_path', $path)->exists()
            || DB::table('manual_assets')->whereLike('path', $path)->exists()
        );
    }

    private static function hasLiveLease(string $prefix): bool
    {
        // Older publishers use this lease digest in the attempt name and have no filesystem marker.
        $now = now()->getTimestamp();

        return DB::table('idempotency_keys')
            ->whereNull('response')
            ->where('locked_until', '>', $now)
            ->where('expires_at', '>', $now)
            ->pluck('owner_token')
            ->contains(static fn(#[SensitiveParameter] string $token): bool => str_starts_with(
                hash('sha256', $token),
                $prefix,
            ));
    }
}
