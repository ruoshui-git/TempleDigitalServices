<?php

namespace Tests\Integration;

use App\Support\IdempotencyOutcome;
use App\Support\PdfPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class IdempotentPdfPublicationTest extends IdempotencyTestCase
{
    private const string PDF = "%PDF-1.4\n%%EOF\n";

    public function test_pdf_takeover_during_render_leaves_only_the_winning_attempt_artifact(): void
    {
        $this->freezeTime();
        Storage::fake('local');
        $scope = $this->scope();
        $publisher = new PdfPublisher();
        $original = $this->reserve($scope);
        $this->expectDomainError('E-IDEMP-PENDING', fn() => $publisher->publishIdempotent(
            $original,
            $scope['resource_public_id'],
            function (string $staging) use ($scope, $publisher): void {
                file_put_contents($staging, self::PDF);
                $this->travel(120)->seconds();
                $this->onContender(fn() => $publisher->publishIdempotent(
                    $this->reserve($scope),
                    $scope['resource_public_id'],
                    static fn(string $path) => file_put_contents($path, self::PDF),
                    function (string $path, string $hash): IdempotencyOutcome {
                        self::assertSame(hash('sha256', self::PDF), $hash);
                        self::assertTrue(Storage::disk('local')->exists($path));
                        $this->recordMutation($path);

                        return IdempotencyOutcome::success(201, 'report', (object) ['revision' => 2]);
                    },
                ));
            },
            static function (): never {
                self::fail('A superseded PDF attempt entered the domain write.');
            },
        ));

        $path = DB::table('cache')->value('value');
        self::assertSame([$path], Storage::disk('local')->allFiles('pdf'));
        self::assertSame(self::PDF, Storage::disk('local')->get($path));
        $this->assertDatabaseCount('audit_events', 1);
        self::assertSame(201, $this->reserve($scope)->outcome?->status);
    }

    public function test_pdf_deterministic_failure_rolls_back_its_reference_and_caches_the_error(): void
    {
        Storage::fake('local');
        $scope = $this->scope();
        $outcome = new PdfPublisher()->publishIdempotent(
            $this->reserve($scope),
            $scope['resource_public_id'],
            static fn(string $path) => file_put_contents($path, self::PDF),
            function (string $path): IdempotencyOutcome {
                self::assertSame(self::PDF, Storage::disk('local')->get($path));
                $this->recordMutation($path);

                return IdempotencyOutcome::error('E-STALE-REVISION');
            },
        );
        self::assertSame([], Storage::disk('local')->allFiles('pdf'));
        $this->assertDatabaseCount('cache', 0);
        $this->assertDatabaseCount('audit_events', 0);
        self::assertEquals($outcome, $this->reserve($scope)->outcome);
    }

    public function test_pdf_commit_before_response_failure_preserves_artifact_and_replay(): void
    {
        Storage::fake('local');
        $scope = $this->scope();
        try {
            new PdfPublisher()->publishIdempotent(
                $this->reserve($scope),
                $scope['resource_public_id'],
                static fn(string $path) => file_put_contents($path, self::PDF),
                function (string $path): IdempotencyOutcome {
                    $this->recordMutation($path);
                    DB::afterCommit(static fn() => throw new RuntimeException('Simulated response loss'));

                    return IdempotencyOutcome::success(201, 'report', (object) ['revision' => 2]);
                },
            );
            self::fail('Expected a response failure after the database commit.');
        } catch (RuntimeException $error) {
            self::assertSame('Simulated response loss', $error->getMessage());
        }

        $this->onContender(function () use ($scope): void {
            $path = DB::table('cache')->value('value');
            self::assertSame([$path], Storage::disk('local')->allFiles('pdf'));
            $this->assertDatabaseCount('audit_events', 1, 'contender');
            self::assertSame(201, $this->reserve($scope)->outcome?->status);
        });
    }
}
