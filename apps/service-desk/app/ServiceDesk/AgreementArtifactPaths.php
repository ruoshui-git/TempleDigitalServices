<?php

namespace App\ServiceDesk;

use App\Support\PdfAttemptLock;
use ErrorException;
use Generator;
use Illuminate\Support\Str;
use RuntimeException;

/** The two Service Desk PDF directory layouts and the files their writers own. */
// @mago-expect lint:cyclomatic-complexity
final class AgreementArtifactPaths
{
    private const string LEASE_ATTEMPT = '/\A[a-f0-9]{16}-[A-Za-z0-9]{19}\z/';

    /** @return Generator<string, string|null> Private publication directories and their legacy lease prefixes. */
    public static function directories(string $root): Generator
    {
        $pdfRoot = $root . DIRECTORY_SEPARATOR . 'pdf';
        foreach (self::entries($pdfRoot) as $attempt) {
            $hasLeasePrefix = preg_match(self::LEASE_ATTEMPT, $attempt) === 1;
            if (!$hasLeasePrefix && !Str::isUuid($attempt)) {
                continue;
            }
            foreach (self::entries($pdfRoot . DIRECTORY_SEPARATOR . $attempt) as $document) {
                if (!Str::isUlid($document)) {
                    continue;
                }
                yield "pdf/{$attempt}/{$document}" => $hasLeasePrefix ? substr($attempt, 0, 16) : null;
            }
        }
        foreach (self::entries($root . DIRECTORY_SEPARATOR . 'pdf-render') as $source) {
            if (!Str::isUuid($source)) {
                continue;
            }
            yield "pdf-render/{$source}" => null;
        }
    }

    /** @return list<string> */
    public static function agedFiles(string $directory, int $cutoff): array
    {
        return array_values(array_filter(
            self::entries($directory),
            static fn(string $name): bool => (
                (
                    in_array(
                        $name,
                        [
                            'pending.pdf',
                            'signature.png',
                            'certificate.json',
                            'certificate.pdf',
                            'document.html',
                            PdfAttemptLock::FILE,
                        ],
                        true,
                    )
                    || preg_match('/\A[a-f0-9]{64}\.pdf\z/', $name) === 1
                )
                && self::isAgedFile($directory . DIRECTORY_SEPARATOR . $name, $cutoff)
            ),
        ));
    }

    public static function isAgedFile(string $path, int $cutoff): bool
    {
        if (is_link($path) || !is_file($path) || realpath($path) !== $path) {
            return false;
        }
        try {
            $modified = filemtime($path);

            return $modified !== false && $modified <= $cutoff;
        } catch (ErrorException) {
            return false;
        }
    }

    public static function isDirectory(string $directory): bool
    {
        return !is_link($directory) && is_dir($directory) && realpath($directory) === $directory;
    }

    /** @return list<string> */
    private static function entries(string $directory): array
    {
        if (!self::isDirectory($directory)) {
            return [];
        }
        try {
            $entries = scandir($directory, SCANDIR_SORT_NONE);
        } catch (ErrorException) {
            $entries = false;
        }
        if ($entries === false) {
            clearstatcache(true, $directory);
            if (!is_dir($directory)) {
                return [];
            }
            throw new RuntimeException('Could not scan private agreement artifacts.');
        }

        return array_values(array_diff($entries, ['.', '..']));
    }
}
