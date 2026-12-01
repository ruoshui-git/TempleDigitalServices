<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\ContractViolation;
use App\CheckCollect\Data\AmendmentInput;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\CanonicalDocument;
use App\CheckCollect\Data\HandoverInput;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\Manifest;
use App\CheckCollect\Data\PrivateFile;
use App\Enums\BatchStatus;
use App\Enums\ReportKind;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Idempotency;
use App\Support\IdempotencyOutcome;
use App\Support\IdempotencyReservation;
use App\Support\PdfPublisher;
use App\Support\Tx;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Throwable;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final readonly class BatchPublication
{
    public function __construct(
        private PdfPublisher $publisher,
    ) {}

    /**
     * @param Closure(CanonicalDocument, string): void $render
     * @return array<string, mixed>
     */
    public function prepare(
        User $actor,
        string $id,
        int $revision,
        #[SensitiveParameter]
        ?string $key,
        Closure $render,
    ): array {
        $reservation = BatchReplay::reserve($actor, $id, 'batch.prepare', $key, ['expected_revision' => $revision]);
        $outcome = $reservation->outcome ?? $this->render(
            $reservation,
            $actor,
            $render,
            static function (string $generatedAt) use ($actor, $id, $revision): array {
                $batch = BatchTransitions::guarded($actor, $id, $revision);

                return [$batch, ReportRecords::original($batch, $generatedAt), []];
            },
        );

        return BatchReplay::result($actor, $id, 'batch.prepare', $outcome);
    }

    /**
     * @param Closure(CanonicalDocument, string): void $render
     * @return array<string, mixed>
     */
    public function amend(
        User $actor,
        string $id,
        AmendmentInput $input,
        #[SensitiveParameter]
        ?string $key,
        Closure $render,
    ): array {
        $reservation = BatchReplay::reserve($actor, $id, 'batch.amend', $key, $input->fingerprint());
        $outcome = $reservation->outcome ?? $this->render(
            $reservation,
            $actor,
            $render,
            static function (string $generatedAt) use ($actor, $id, $input): array {
                $batch = CheckCollectPolicy::amendment($actor, $id);
                [$manifest, $deltas] = ReportRecords::amendment($batch, $actor, $input, $generatedAt);

                return [$batch, $manifest, $deltas];
            },
        );

        return BatchReplay::result($actor, $id, 'batch.amend', $outcome);
    }

    /**
     * @param Closure(CanonicalDocument, string): void $render
     * @param Closure(string): array{Batch, CanonicalDocument, list<array<string, mixed>>} $candidate
     */
    private function render(
        IdempotencyReservation $reservation,
        User $actor,
        Closure $render,
        Closure $candidate,
    ): IdempotencyOutcome {
        $id = $reservation->scope['resource_public_id'];
        $amendment = $reservation->scope['action'] === 'batch.amend';
        $generatedAt = Input::now();
        try {
            [, $document] = Tx::write(static fn() => $candidate($generatedAt));
        } catch (Throwable $error) {
            $outcome = self::rejection($error);
            if ($outcome === null) {
                Idempotency::release($reservation);
                throw $error;
            }

            return Idempotency::mutate($reservation, static fn() => $outcome);
        }

        return $this->publisher->publishIdempotent(
            $reservation,
            $id,
            static fn(string $path) => RenderActivity::run($path, static fn() => $render($document, $path)),
            static fn(string $path, string $hash) => self::attempt(static function () use (
                $candidate,
                $generatedAt,
                $document,
                $path,
                $hash,
                $amendment,
                $actor,
                $id,
            ): IdempotencyOutcome {
                [$batch, $validated, $deltas] = $candidate($generatedAt);
                if (!hash_equals($document->sha256, $validated->sha256)) {
                    ($amendment ? ContractError::ReportRevision : ContractError::StaleRevision)->fail();
                }
                $report = ReportRecords::publish(
                    $batch,
                    $actor,
                    $validated,
                    new PrivateFile('application/pdf', $hash, $path),
                    $deltas,
                );
                if ($amendment) {
                    History::audit($actor, 'batch', $batch->public_id, 'amend', ['report_revision' => $report]);
                } else {
                    BatchTransitions::apply(
                        $batch,
                        $actor,
                        'prepare',
                        [
                            'status' => 'prepared',
                            'prepared_at' => $generatedAt,
                        ],
                        $report,
                    );
                }

                return self::success($id, $report, $amendment ? 201 : 200);
            }),
        );
    }

    /** @return array<string, mixed> */
    public function submit(User $actor, string $id, HandoverInput $input, #[SensitiveParameter] ?string $key): array
    {
        $expected = $input->expected ?? Input::invalid('expected_revision');
        $reservation = BatchReplay::reserve($actor, $id, 'batch.submit', $key, $input->fingerprint());
        $outcome =
            $reservation->outcome ?? Idempotency::mutate($reservation, static fn() => self::attempt(static function () use (
                $actor,
                $id,
                $expected,
                $input,
            ): IdempotencyOutcome {
                $batch = BatchTransitions::guarded($actor, $id, $expected);
                if ($batch->status !== BatchStatus::Prepared) {
                    ContractError::Transition->fail();
                }
                $report = BatchView::reports($batch, false)->where('kind', ReportKind::Original->value)->first();
                if ($report === null || $report->report_revision !== $input->selected) {
                    ContractError::ReportRevision->fail();
                }
                self::verifyHandoverReport($report);
                $now = Input::now();
                ReportRecords::handover($batch, $actor, $report, 'initial', $now);
                BatchTransitions::apply(
                    $batch,
                    $actor,
                    'submit',
                    [
                        'status' => 'submitted',
                        'submitted_at' => $now,
                        'submitted_by' => $actor->id,
                        'submitted_report_revision' => $report->report_revision,
                    ],
                    $report->report_revision,
                );

                return self::success($id, $report->report_revision);
            }));

        return BatchReplay::result($actor, $id, 'batch.submit', $outcome);
    }

    /** @return array<string, mixed> */
    public function handover(
        User $actor,
        string $id,
        int $revision,
        HandoverInput $input,
        #[SensitiveParameter]
        ?string $key,
    ): array {
        $reservation = BatchReplay::reserve($actor, $id, 'batch.handover', $key, $input->fingerprint(), $revision);
        $outcome =
            $reservation->outcome ?? Idempotency::mutate($reservation, static fn() => self::attempt(static function () use (
                $actor,
                $id,
                $revision,
                $input,
            ): IdempotencyOutcome {
                $batch = CheckCollectPolicy::handover($actor, $id);
                $report = CheckCollectPolicy::report($actor, $id, $revision);
                if ($batch->status !== BatchStatus::Submitted) {
                    ContractError::Transition->fail();
                }
                if (
                    $revision !== $input->selected
                    || $report->kind !== ReportKind::Amended
                    || $report->invalidated_at !== null
                    || $revision <= BatchView::effective($batch)
                ) {
                    ContractError::ReportRevision->fail();
                }
                self::verifyHandoverReport($report);
                ReportRecords::handover($batch, $actor, $report, 'amended', Input::now());
                History::audit($actor, 'batch', $id, 'handover', ['report_revision' => $revision]);

                return self::success($id, $revision, 201);
            }));

        return BatchReplay::result($actor, $id, 'batch.handover', $outcome, $revision);
    }

    private static function verifyHandoverReport(BatchReport $report): void
    {
        Manifest::read($report);
        $hash = Storage::disk('local')->checksum($report->pdf_path, ['checksum_algo' => 'sha256']);
        if ($hash === false || !hash_equals($report->pdf_sha256, $hash)) {
            ContractError::ReportRevision->fail();
        }
    }

    /** @param Closure(): IdempotencyOutcome $mutation */
    private static function attempt(Closure $mutation): IdempotencyOutcome
    {
        try {
            return $mutation();
        } catch (ValidationException|ContractViolation $error) {
            return self::rejection($error) ?? throw $error;
        }
    }

    private static function rejection(Throwable $error): ?IdempotencyOutcome
    {
        if ($error instanceof ValidationException) {
            return IdempotencyOutcome::error('E-VALIDATION', array_keys($error->errors()));
        }
        if (
            $error instanceof ContractViolation
            && in_array(
                $error->error,
                [
                    ContractError::ReportRevision,
                    ContractError::StaleRevision,
                    ContractError::AttachmentRequired,
                ],
                true,
            )
        ) {
            return IdempotencyOutcome::error($error->error->value);
        }

        return null;
    }

    private static function success(string $batch, int $revision, int $status = 200): IdempotencyOutcome
    {
        return IdempotencyOutcome::success(
            $status,
            'report',
            (object) ['batch_public_id' => $batch, 'report_revision' => $revision],
        );
    }
}
