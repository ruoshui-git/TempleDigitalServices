<?php

namespace App\Http\Controllers;

use App\Support\DiagnosticsEvidence;
use App\Support\SanitizedErrors;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\Process\ExecutableFinder;
use ZipArchive;

final class DiagnosticsController
{
    public function __invoke(Migrator $migrator): JsonResponse
    {
        $extensions = [];
        foreach (['pdo_sqlite', 'sqlite3', 'openssl', 'mbstring', 'fileinfo', 'gd', 'zip'] as $extension) {
            $version = phpversion($extension);
            $extensions[$extension] = $version === false ? null : $version;
        }

        $migrations = array_keys($migrator->getMigrationFiles(database_path('migrations')));
        $repository = $migrator->getRepository();
        $applied = $repository->repositoryExists() ? count(array_intersect($migrations, $repository->getRan())) : 0;

        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }

        $chrome = config('laravel-pdf.chrome.chrome_binary');
        $finder = new ExecutableFinder();
        $chromeFound = is_string($chrome) && is_file($chrome) && is_executable($chrome);
        foreach (['chrome', 'google-chrome', 'chromium', 'chromium-headless-shell'] as $candidate) {
            $chromeFound = $chromeFound || $finder->find($candidate) !== null;
        }

        $cookie = config('session.cookie');
        $peer = config('tds.peer_session_cookie');

        $sqlite = (string) DB::scalar('SELECT sqlite_version()');

        $provenance = DiagnosticsEvidence::provenance();

        return response()->json([
            'app' => 'check-collect',
            'health' => 'ok',
            'version' => DiagnosticsEvidence::version(config('tds.version')),
            'php' => PHP_VERSION,
            'sqlite' => $sqlite,
            'extensions' => $extensions,
            'frankenphp' => PHP_SAPI === 'frankenphp'
                ? DiagnosticsEvidence::frankenphpVersion(config('tds.frankenphp_version'))
                : null,
            'migrations' => ['applied' => $applied, 'pending' => count($migrations) - $applied],
            'checks' => [
                'sqlite_supported' => version_compare($sqlite, '3.45.0', '>='),
                'debug_off' => config('app.debug') === false,
                'key_set' => is_string($key) && Encrypter::supported($key, (string) config('app.cipher')),
                'storage_writable' => is_writable(storage_path('app/private')) && is_writable(storage_path('logs')),
                'chrome_found' => $chromeFound,
                'fonts_present' =>
                    is_readable((string) config('laravel-pdf.fonts.regular'))
                        && is_readable((string) config('laravel-pdf.fonts.bold')),
                'csp_on' => Vite::cspNonce() !== null,
                'peer_cookie_distinct' => $cookie !== $peer,
                'zip_aes_256_supported' =>
                    extension_loaded('zip') && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256),
            ],
            'recent_errors' => SanitizedErrors::recent(),
            'provenance' => $provenance,
            'test_results' => DiagnosticsEvidence::testResults('check-collect', $provenance),
        ])->header('Cache-Control', 'private, no-store');
    }
}
