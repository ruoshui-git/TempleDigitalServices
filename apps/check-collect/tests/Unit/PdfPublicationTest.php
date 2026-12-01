<?php

declare(strict_types=1);

use App\Support\PdfPublisher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Schema::create('pdf_publication_test', function (Blueprint $table): void {
        $table->unsignedInteger('revision');
        $table->string('path')->nullable();
        $table->string('hash')->nullable();
    });
    DB::table('pdf_publication_test')->insert(['revision' => 0]);
});

afterEach(function (): void {
    Schema::dropIfExists('pdf_publication_test');
});

test('publishes the hashed private file before the write and keeps it after commit', function (): void {
    $id = (string) Str::ulid();
    $pdf = "%PDF-1.4\n%%EOF\n";
    $path = new PdfPublisher()->publish(
        $id,
        function (string $temporary) use ($pdf): void {
            expect(DB::connection()->transactionLevel())->toBe(0);
            file_put_contents($temporary, $pdf);
        },
        function (string $path, string $hash) use ($pdf, $id): string {
            expect(DB::connection()->transactionLevel())->toBe(1);
            expect($hash)->toBe(hash('sha256', $pdf));
            expect($path)->toEndWith("/{$id}/{$hash}.pdf");
            expect(Storage::disk('local')->get($path))->toBe($pdf);

            $updated = DB::table('pdf_publication_test')
                ->where('revision', 0)
                ->update([
                    'revision' => 1,
                    'path' => $path,
                    'hash' => $hash,
                ]);
            expect($updated)->toBe(1);

            return $path;
        },
    );

    expect(DB::table('pdf_publication_test')->value('path'))->toBe($path);
    expect(Storage::disk('local')->allFiles('pdf'))->toBe([$path]);
});

test('a rejected write removes only its own file when another attempt commits identical bytes', function (): void {
    $publisher = new PdfPublisher();
    $id = (string) Str::ulid();
    $pdf = "%PDF-1.4\n%%EOF\n";
    $render = static function (string $temporary) use ($pdf): void {
        file_put_contents($temporary, $pdf);
    };
    $winner = $publisher->publish($id, $render, function (string $path, string $hash): string {
        DB::table('pdf_publication_test')
            ->where('revision', 0)
            ->update([
                'revision' => 1,
                'path' => $path,
                'hash' => $hash,
            ]);

        return $path;
    });

    expect(fn() => $publisher->publish($id, $render, function (string $path, string $hash) use ($winner): void {
        expect($path)->not->toBe($winner);
        expect($hash)->toBe(DB::table('pdf_publication_test')->value('hash'));
        expect(Storage::disk('local')->exists($path))->toBeTrue();

        // Simulate earlier changes in the losing write that must roll back too.
        DB::table('pdf_publication_test')->update(['path' => $path]);
        if (DB::table('pdf_publication_test')->where('revision', 0)->update(['revision' => 1]) === 0) {
            throw new DomainException('Stale revision');
        }
    }))->toThrow(DomainException::class, 'Stale revision');

    expect(DB::table('pdf_publication_test')->value('path'))->toBe($winner);
    expect(Storage::disk('local')->allFiles('pdf'))->toBe([$winner]);
    expect(Storage::disk('local')->get($winner))->toBe($pdf);
});

test('cleans up a partial render before any write', function (): void {
    expect(fn() => new PdfPublisher()->publish(
        (string) Str::ulid(),
        function (string $temporary): void {
            file_put_contents($temporary, '%PDF-');
            throw new RuntimeException('render failed');
        },
        fn() => throw new LogicException('Unexpected write'),
    ))
        ->toThrow(RuntimeException::class, 'render failed');

    expect(DB::table('pdf_publication_test')->value('path'))->toBeNull();
    expect(Storage::disk('local')->allFiles('pdf'))->toBe([]);
});

test('keeps the artifact when a callback fails after the write has committed', function (): void {
    expect(fn() => new PdfPublisher()->publish(
        (string) Str::ulid(),
        function (string $temporary): void {
            file_put_contents($temporary, "%PDF-1.4\n%%EOF\n");
        },
        function (string $path, string $hash): void {
            DB::table('pdf_publication_test')
                ->where('revision', 0)
                ->update([
                    'revision' => 1,
                    'path' => $path,
                    'hash' => $hash,
                ]);
            DB::afterCommit(static fn() => throw new RuntimeException('After commit failed'));
        },
    ))
        ->toThrow(RuntimeException::class, 'After commit failed');

    $path = DB::table('pdf_publication_test')->value('path');
    expect($path)->toBeString();
    expect(Storage::disk('local')->allFiles('pdf'))->toBe([$path]);
});
