<?php

namespace App\Support;

use ErrorException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ExceptionInterface;

// Explicit checks allowlist the inputs and output fields for shareable diagnostics.
// @mago-expect lint:cyclomatic-complexity
final class DiagnosticsEvidence
{
    private const string SHA = '/\A[0-9a-f]{40}\z/';

    public static function version(mixed $value): ?string
    {
        // Accept the release tags and abbreviated revisions used by git describe.
        return is_string($value)
        && preg_match(
            '/\A(?:v?\d{1,6}\.\d{1,6}\.\d{1,6}(?:-demo)?(?:-\d{1,8}-g[0-9a-f]{7,40})?|[0-9a-f]{7,40})(?:-dirty)?\z/',
            $value,
        ) === 1
            ? $value
            : null;
    }

    public static function frankenphpVersion(mixed $value): ?string
    {
        return is_string($value)
        && preg_match('/\A(?:FrankenPHP\s+)?v?(\d{1,6}\.\d{1,6}\.\d{1,6})(?:\s|\z)/i', $value, $parts) === 1
            ? $parts[1]
            : null;
    }

    /** @return array{source: 'git'|'build_stamp'|'unknown', status: 'clean'|'dirty'|'stamped'|'unknown', commit_sha: ?string} */
    public static function provenance(): array
    {
        $unknown = ['source' => 'unknown', 'status' => 'unknown', 'commit_sha' => null];
        $appPath = base_path();
        $root = dirname($appPath, 2);
        $bootstrap = basename(dirname($appPath)) . '/' . basename($appPath) . '/bootstrap/app.php';
        if (file_exists(base_path('.git'))) {
            $root = $appPath;
            $bootstrap = 'bootstrap/app.php';
        }
        if (!file_exists($root . '/.git')) {
            $stamp = self::sha(config('tds.build_sha'));

            return (
                $stamp === null ? $unknown : ['source' => 'build_stamp', 'status' => 'stamped', 'commit_sha' => $stamp]
            );
        }

        $git = Process::path($root)->timeout(2)->env([
            'GIT_DIR' => false,
            'GIT_WORK_TREE' => false,
            'GIT_INDEX_FILE' => false,
            'GIT_COMMON_DIR' => false,
            'GIT_CEILING_DIRECTORIES' => dirname($root),
            'GIT_OPTIONAL_LOCKS' => '0',
        ]);

        try {
            $head = $git->run(['git', 'rev-parse', '--verify', 'HEAD^{commit}']);
            $sha = $head->successful() ? self::sha(trim($head->output())) : null;
            if ($sha === null) {
                return $unknown;
            }
            // An app can be installed inside an unrelated repository. Require its entry point in HEAD.
            if (!$git->run(['git', 'cat-file', '-e', $sha . ':' . $bootstrap])->successful()) {
                return $unknown;
            }
            $status = $git->run([
                'git',
                '-c',
                'core.fsmonitor=false',
                'status',
                '--porcelain=v1',
                '--untracked-files=normal',
            ]);
            $confirmedHead = $git->run(['git', 'rev-parse', '--verify', 'HEAD^{commit}']);
        } catch (ExceptionInterface) {
            return $unknown;
        }

        if (!$status->successful() || !$confirmedHead->successful() || trim($confirmedHead->output()) !== $sha) {
            return $unknown;
        }

        return ['source' => 'git', 'status' => $status->output() === '' ? 'clean' : 'dirty', 'commit_sha' => $sha];
    }

    /**
     * @param array{status: string, commit_sha: ?string} $provenance
     * @return array{source: 'pest', commit_sha: string, status: 'passed'|'failed', tests: int, failures: int, errors: int,
     *     skipped: int}|null
     */
    public static function testResults(string $app, array $provenance): ?array
    {
        if (!in_array($provenance['status'], ['clean', 'stamped'], true) || $provenance['commit_sha'] === null) {
            return null;
        }

        $report = self::readReport();
        if (
            $report === null
            || count($report) !== 9
            || ($report['schema'] ?? null) !== 1
            || ($report['app'] ?? null) !== $app
            || ($report['source'] ?? null) !== 'pest'
            || ($report['commit_sha'] ?? null) !== $provenance['commit_sha']
            || !in_array($report['exit_code'] ?? null, [0, 1, 2], true)
        ) {
            return null;
        }

        $tests = self::count($report['tests'] ?? null);
        $failures = self::count($report['failures'] ?? null);
        $errors = self::count($report['errors'] ?? null);
        $skipped = self::count($report['skipped'] ?? null);
        if (
            $tests === null
            || $tests === 0
            || $failures === null
            || $errors === null
            || $skipped === null
            || ($failures + $errors + $skipped) > $tests
            || $report['exit_code'] === 0 && (($failures + $errors) > 0 || $skipped === $tests)
        ) {
            return null;
        }

        return [
            'source' => 'pest',
            'commit_sha' => $provenance['commit_sha'],
            'status' => $report['exit_code'] === 0 ? 'passed' : 'failed',
            'tests' => $tests,
            'failures' => $failures,
            'errors' => $errors,
            'skipped' => $skipped,
        ];
    }

    /** @return array<array-key, mixed>|null */
    private static function readReport(): ?array
    {
        $path = storage_path('app/private/diagnostics-tests.json');
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        // The report contains only small, structured fields. Never read arbitrary-size files.
        try {
            $json = file_get_contents($path, length: 4097);
        } catch (ErrorException) {
            return null;
        }
        if ($json === false || strlen($json) > 4096) {
            return null;
        }

        $report = json_decode($json, true, 4);

        return is_array($report) ? $report : null;
    }

    private static function sha(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::SHA, $value) === 1 ? $value : null;
    }

    private static function count(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 1_000_000 ? $value : null;
    }
}
