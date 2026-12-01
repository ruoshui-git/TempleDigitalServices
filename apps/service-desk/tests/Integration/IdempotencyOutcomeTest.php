<?php

namespace Tests\Integration;

use App\Support\Idempotency;
use App\Support\IdempotencyOutcome;
use App\Support\IdempotencyOutcomeCodec;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class IdempotencyOutcomeTest extends IdempotencyTestCase
{
    #[DataProvider('cacheableErrors')]
    public function test_safe_deterministic_errors_replay_after_rolling_back_domain_writes(
        string $code,
        int $status,
    ): void {
        $scope = $this->scope();
        $fields = $status === 422 ? ['expected_revision'] : [];
        Idempotency::mutate($this->reserve($scope), function () use ($code, $fields): IdempotencyOutcome {
            $this->recordMutation();

            return IdempotencyOutcome::error($code, $fields);
        });

        $outcome = $this->reserve($scope)->outcome;
        self::assertSame($status, $outcome?->status);
        self::assertSame($code, $outcome->errorCode);
        self::assertSame($fields, $outcome->fields);
        self::assertNull($outcome->reference);
        $this->assertDatabaseCount('cache', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public static function cacheableErrors(): array
    {
        return [
            ['E-VALIDATION',          422],
            ['E-ATTACHMENT-REQUIRED', 422],
            ['E-SIGNATURE',           422],
            ['E-IMG-RESOLUTION',      422],
            ['E-STALE-REVISION',      409],
            ['E-STALE-SCREEN',        409],
            ['E-REVIEW-STALE',        409],
            ['E-REPORT-REVISION',     409],
        ];
    }

    public function test_uncacheable_errors_and_unsafe_field_identifiers_release_the_attempt(): void
    {
        $scope = $this->scope();
        foreach ([
            static fn() => IdempotencyOutcome::error('E-TRANSITION'),
            static fn() => IdempotencyOutcome::error('E-UNEXPECTED'),
            static fn() => IdempotencyOutcome::error('E-VALIDATION', ['value from user input']),
        ] as $errorOutcome) {
            try {
                Idempotency::mutate($this->reserve($scope), $errorOutcome);
                self::fail('An unsafe outcome was cached.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseCount('idempotency_keys', 0);
            }
        }

        $this->expectHttpStatus(503, fn() => Idempotency::mutate($this->reserve($scope), function (): never {
            $this->recordMutation();
            abort(503);
        }));
        $this->assertDatabaseCount('idempotency_keys', 0);
        $this->assertDatabaseCount('cache', 0);
        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_byte_cap_preserves_json_shapes_and_replay_references_large_wire_dtos(): void
    {
        $scope = $this->scope();
        $empty = IdempotencyOutcome::success(200, 'report', (object) ['path_hint' => '']);
        $available = IdempotencyOutcomeCodec::MAX_BYTES - strlen(IdempotencyOutcomeCodec::encode($empty));
        $exact = str_repeat('演', intdiv($available, 3)) . str_repeat('x', $available % 3);
        $boundary = IdempotencyOutcome::success(200, 'report', (object) ['path_hint' => $exact]);
        Idempotency::mutate($this->reserve($scope), static fn() => $boundary);
        self::assertSame(
            IdempotencyOutcomeCodec::MAX_BYTES,
            DB::scalar('SELECT length(CAST(response AS BLOB)) FROM idempotency_keys'),
        );

        $reserveAnother = fn() => $this->reserve($scope, key: 'another_fictional_key');
        try {
            Idempotency::mutate($reserveAnother(), static fn() => IdempotencyOutcome::success(
                200,
                'report',
                (object) ['path_hint' => $exact . 'x'],
            ));
            self::fail('An oversized reference was stored.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount('idempotency_keys', 1);
        }

        $wire = (object) ['revision' => 2, 'rows' => str_repeat('演', 30_000)];
        self::assertGreaterThan(65_536, strlen(json_encode($wire, JSON_UNESCAPED_UNICODE)));
        $reference = IdempotencyOutcome::success(
            201,
            'report',
            (object) [
                'revision' => $wire->revision,
                'options' => (object) [],
                'slots' => [],
            ],
        );
        $attempt = $reserveAnother();
        Idempotency::mutate($attempt, static fn() => $reference);
        $replayed = $reserveAnother()->outcome;
        self::assertEquals($reference, $replayed);
        self::assertSame('{"options":{},"revision":2,"slots":[]}', json_encode($replayed->reference));
        self::assertLessThan(200, strlen(DB::table('idempotency_keys')->where('id', $attempt->id)->value('response')));
    }
}
