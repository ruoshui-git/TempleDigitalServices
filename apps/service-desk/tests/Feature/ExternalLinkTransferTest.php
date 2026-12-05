<?php

namespace Tests\Feature;

use App\Models\ExternalApp;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Integration\FileBackedSqliteTestCase;

final class ExternalLinkTransferTest extends FileBackedSqliteTestCase
{
    private const string ORIGIN = 'https://example-temple.chmeetings.com';
    private const string URL = self::ORIGIN . '/fixture?test=1';

    public function test_reset_exports_only_chmeetings_and_restores_multiple_rows_with_new_ids(): void
    {
        $original = $this->database;
        $file = $original . '.links.json';
        try {
            DB::table('external_apps')
                ->where('key', 'chmeetings')
                ->update([
                    'url' => self::URL,
                    'origin' => self::ORIGIN,
                    'status' => 'active',
                    'note' => 'Fixture note',
                ]);
            $this->create('another-form', 'https://deep.example-temple.chmeetings.com');
            $this->create('other-app', 'https://other.example.test');
            $ids = ExternalApp::query()->pluck('public_id', 'key');

            $this->artisan('tds:external-links', ['operation' => 'export', 'file' => $file])->assertSuccessful();
            self::assertSame(
                ['another-form', 'chmeetings'],
                array_column(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), 'key'),
            );
            $exported = (string) file_get_contents($file);
            $this->create('later-form', 'https://later.example-temple.chmeetings.com');
            $this
                ->artisan('tds:external-links', ['operation' => 'export', 'file' => $file])
                ->expectsOutput(__('desk.external_transfer_failed'))
                ->assertFailed();
            // A second export never replaces the first backup or leaves its temporary file behind.
            self::assertSame($exported, file_get_contents($file));
            self::assertSame([], glob(dirname($file) . DIRECTORY_SEPARATOR . '.external-links-*'));
            ExternalApp::query()->whereKey('later-form')->delete();

            $replacement = tempnam(sys_get_temp_dir(), 'tds-reset-');
            if ($replacement === false) {
                self::fail('Could not create the replacement SQLite file.');
            }
            $this->database = $replacement;
            config(['database.connections.sqlite.database' => $replacement]);
            DB::purge('sqlite');
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            self::assertDatabaseMissing('external_apps', ['key' => 'other-app']);
            $this->artisan('tds:external-links', ['operation' => 'import', 'file' => $file])->assertSuccessful();
            self::assertDatabaseHas('external_apps', [
                'key' => 'chmeetings',
                'url' => self::URL,
                'origin' => self::ORIGIN,
                'status' => 'active',
                'note' => 'Fixture note',
            ]);
            self::assertDatabaseHas('external_apps', [
                'key' => 'another-form',
                'name_zh' => '示例',
                'name_en' => 'Fixture',
                'url' => 'https://deep.example-temple.chmeetings.com/fixture',
                'status' => 'blocked',
            ]);
            self::assertNotSame($ids['chmeetings'], ExternalApp::query()->findOrFail('chmeetings')->public_id);
            self::assertNotSame($ids['another-form'], ExternalApp::query()->findOrFail('another-form')->public_id);
            self::assertDatabaseMissing('external_apps', ['key' => 'other-app']);
            self::assertDatabaseCount('audit_events', 0);
        } finally {
            if ($this->database !== $original) {
                unlink($original);
            }
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_short_write_leaves_no_backup_or_temporary_file(): void
    {
        $this->create('fixture', self::ORIGIN);
        // Limit the exporter to a single byte in an isolated PHP process.
        $worker = <<<'PHP_WORKER'
            namespace App\ServiceDesk;

            function fwrite($handle, $data) {
                $written = \fwrite($handle, $data, 1);
                if ($written === 1 && strlen($data) > $written) {
                    echo "short write\n";
                }

                return $written;
            }

            require './vendor/autoload.php';
            $app = require './bootstrap/app.php';
            $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            config(['database.connections.sqlite.database' => base64_decode($argv[1])]);
            exit($kernel->call('tds:external-links', ['operation' => 'export', 'file' => base64_decode($argv[2])]));
            PHP_WORKER;

        $directory = $this->database . '.export';
        mkdir($directory, 0o700);
        try {
            $file = $directory . DIRECTORY_SEPARATOR . 'external-links-reset.json';
            $process = new Process([
                PHP_BINARY,
                '-r',
                $worker,
                base64_encode($this->database),
                base64_encode($file),
            ], base_path());
            self::assertSame(1, $process->run(), $process->getErrorOutput());
            self::assertSame("short write\n", $process->getOutput());
            self::assertFileDoesNotExist($file);
            self::assertSame(['.', '..'], scandir($directory));
        } finally {
            foreach (new \FilesystemIterator($directory) as $artifact) {
                unlink($artifact->getPathname());
            }
            rmdir($directory);
        }
    }

    #[TestWith([['key' => 'fixture']])]
    #[TestWith([['key' => 'chmeetings-test']])]
    #[TestWith([['key' => 'other', 'origin' => 'https://other.example.test']])]
    #[TestWith([['key' => 'other', 'url' => 'https://other.example.test/', 'origin' => 'https://other.example.test']])]
    #[TestWith([['key' => 'other', 'url' => self::URL . '#fragment']])]
    public function test_invalid_import_preserves_file_and_rejects_whole_batch(array $override): void
    {
        $file = $this->database . '.links.json';
        $entry = [
            'key' => 'fixture',
            'names' => ['zh' => '示例', 'en' => 'Fixture'],
            'origin' => self::ORIGIN,
            'status' => 'active',
            'url' => self::URL,
            'note' => null,
        ];
        $json = json_encode([$entry, [...$entry, ...$override]], JSON_THROW_ON_ERROR);
        file_put_contents($file, $json);
        try {
            $this
                ->artisan('tds:external-links', ['operation' => 'import', 'file' => $file])
                ->expectsOutput(__('desk.external_transfer_failed'))
                ->assertFailed();
            self::assertDatabaseCount('external_apps', 1);
            self::assertSame($json, file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    private function create(string $key, string $origin): void
    {
        $app = new ExternalApp();
        $app->key = $key;
        $app->name_zh = '示例';
        $app->name_en = 'Fixture';
        $app->url = $origin . '/fixture';
        $app->origin = $origin;
        $app->mode = 'iframe';
        $app->status = 'blocked';
        $app->save();
    }
}
