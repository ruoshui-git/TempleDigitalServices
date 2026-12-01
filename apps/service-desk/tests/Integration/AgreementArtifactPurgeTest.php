<?php

namespace Tests\Integration;

use App\ServiceDesk\AgreementArtifactPurge;
use App\Support\PdfAttemptLock;
use App\Support\PdfPublisher;
use ErrorException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class AgreementArtifactPurgeTest extends IdempotencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Storage::fake('local');
    }

    public function test_purge_reaps_abandoned_staging_and_final_files_and_preserves_fresh_and_unrelated_files(): void
    {
        $directory = self::directory();
        $orphans = [
            "{$directory}/signature.png",
            "{$directory}/certificate.json",
            "{$directory}/certificate.pdf",
            "{$directory}/pending.pdf",
            $directory . '/' . self::finalPdf(),
            $directory . '/' . PdfAttemptLock::FILE,
            'pdf-render/' . Str::uuid() . '/document.html',
        ];
        foreach ($orphans as $path) {
            self::writeAged($path);
        }
        $fresh = self::directory() . '/signature.png';
        $unrelated = ["{$directory}/unrelated.pdf", 'pdf/other/' . Str::ulid() . '/signature.png'];
        foreach ($unrelated as $path) {
            self::writeAged($path);
        }
        $disk = Storage::disk('local');
        $disk->put($fresh, 'fictional fresh signature');
        self::assertTrue(touch($disk->path($fresh), now()->getTimestamp() - 86_399));

        $this
            ->artisan('tds:purge-agreement-artifacts')
            ->expectsOutput(__('guided.artifact_purge.removed', ['count' => 7]))
            ->assertSuccessful();
        foreach ($orphans as $path) {
            $disk->assertMissing($path);
        }
        $disk->assertExists([$fresh, ...$unrelated]);
        self::assertSame(0, AgreementArtifactPurge::run());
    }

    public function test_purge_preserves_a_manual_asset_referenced_inside_the_agreement_tree(): void
    {
        $path = self::directory() . '/' . self::finalPdf();
        self::writeAged($path);
        DB::table('manual_assets')->insert([
            'public_id' => (string) Str::ulid(),
            'path' => $path,
            'sha256' => hash('sha256', 'fictional artifact'),
            'mime' => 'application/pdf',
            'pages' => 1,
        ]);

        self::assertSame(0, AgreementArtifactPurge::run());
        Storage::disk('local')->assertExists($path);
    }

    public function test_purge_preserves_in_flight_files_during_render_and_through_commit(): void
    {
        $disk = Storage::disk('local');
        $path = new PdfPublisher()->publish(
            (string) Str::ulid(),
            function (string $staging): void {
                file_put_contents($staging, "%PDF-1.4\n%%EOF\n");
                self::assertTrue(touch($staging, now()->getTimestamp() - 86_400));
                self::assertSame(0, $this->onContender(AgreementArtifactPurge::run(...)));
                self::assertFileExists($staging);
            },
            function (string $path) use ($disk): string {
                DB::afterCommit(function () use ($disk, $path): void {
                    self::assertSame(0, $this->onContender(AgreementArtifactPurge::run(...)));
                    $disk->assertExists($path);
                });

                return $path;
            },
        );

        $disk->assertMissing(dirname($path) . '/' . PdfAttemptLock::FILE);
        self::assertSame(1, AgreementArtifactPurge::run());
        $disk->assertMissing($path);
    }

    public function test_purge_preserves_legacy_attempts_with_live_leases_until_they_expire(): void
    {
        $reservation = $this->reserve($this->scope());
        self::assertNotNull($reservation->ownerToken);
        $attempt = substr(hash('sha256', $reservation->ownerToken), 0, 16) . '-' . Str::random(19);
        $path = 'pdf/' . $attempt . '/' . Str::ulid() . '/signature.png';
        self::writeAged($path);

        self::assertSame(0, AgreementArtifactPurge::run());
        Storage::disk('local')->assertExists($path);
        $this->travel(121)->seconds();
        self::assertSame(1, AgreementArtifactPurge::run());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_purge_preserves_aged_html_while_its_private_render_lock_is_held(): void
    {
        $disk = Storage::disk('local');
        $directory = 'pdf-render/' . Str::uuid();
        $path = $directory . '/document.html';
        $disk->makeDirectory($directory);
        $lock = PdfAttemptLock::acquire($disk->path($directory . '/' . PdfAttemptLock::FILE));
        try {
            self::writeAged($path);
            self::assertSame(0, AgreementArtifactPurge::run());
            $disk->assertExists($path);
        } finally {
            fclose($lock);
        }

        self::assertSame(1, AgreementArtifactPurge::run());
        $disk->assertMissing($path);
    }

    public function test_purge_skips_linked_attempt_directories_and_files(): void
    {
        $directory = self::directory();
        $disk = Storage::disk('local');
        $outside = 'unrelated/' . Str::ulid() . '/signature.png';
        self::writeAged($outside);
        $disk->makeDirectory($directory);
        $target = $disk->path($outside);
        $fileLink = $disk->path($directory . '/signature.png');
        $directoryLink = $disk->path(dirname(self::directory()));
        try {
            try {
                self::assertTrue(symlink(dirname(dirname($target)), $directoryLink));
                self::assertTrue(symlink($target, $fileLink));
            } catch (ErrorException) {
                $this->markTestSkipped('Creating symbolic links requires OS support and permission.');
            }

            self::assertSame(0, AgreementArtifactPurge::run());
            $disk->assertExists($outside);
            self::assertTrue(is_link($fileLink));
        } finally {
            if (is_link($fileLink)) {
                unlink($fileLink);
            }
            if (is_link($directoryLink)) {
                if (PHP_OS_FAMILY === 'Windows') {
                    rmdir($directoryLink);
                } else {
                    unlink($directoryLink);
                }
            }
        }
    }

    private static function directory(): string
    {
        return 'pdf/' . Str::uuid() . '/' . Str::ulid();
    }

    private static function finalPdf(): string
    {
        return hash('sha256', 'fictional orphan PDF') . '.pdf';
    }

    private static function writeAged(string $path): void
    {
        $disk = Storage::disk('local');
        $disk->put($path, 'fictional artifact');
        self::assertTrue(touch($disk->path($path), now()->getTimestamp() - 86_400));
    }
}
