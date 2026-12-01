<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\AmendmentInput;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\CanonicalDocument;
use App\CheckCollect\Data\CheckValues;
use App\CheckCollect\Data\Manifest;
use App\CheckCollect\Data\PrivateFile;
use App\Enums\BatchStatus;
use App\Enums\CheckStatus;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\Check;
use App\Models\User;
use App\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class ReportRecords
{
    public static function nextRevision(Batch $batch): int
    {
        return (int) BatchView::reports($batch)->reorder()->max('report_revision') + 1;
    }

    public static function original(Batch $batch, string $generatedAt): CanonicalDocument
    {
        if ($batch->status !== BatchStatus::Open) {
            ContractError::Transition->fail();
        }
        $checks = Manifest::members($batch);
        if (
            $checks->isEmpty() || $checks->contains(static fn(Check $check) => $check->status !== CheckStatus::Accepted)
        ) {
            ContractError::Transition->fail();
        }

        return Manifest::original($batch, self::nextRevision($batch), $generatedAt);
    }

    public static function latest(Batch $batch): BatchReport
    {
        return BatchView::reports($batch, false)->first() ?? ContractError::ReportRevision->fail();
    }

    /**
     * @return array{CanonicalDocument, list<array<string, mixed>>}
     */
    public static function amendment(Batch $batch, User $actor, AmendmentInput $input, string $generatedAt): array
    {
        if ($batch->status !== BatchStatus::Submitted) {
            ContractError::Transition->fail();
        }
        $latest = self::latest($batch);
        if ($latest->report_revision !== $input->base) {
            ContractError::ReportRevision->fail(BatchView::amendmentConflict($batch, $latest));
        }
        $manifest = Manifest::read($latest);
        $rowIndexes = array_column($manifest['rows'], 'seq', 'check_public_id');
        $deltas = $input->deltas;
        foreach ($deltas as $delta) {
            if (!isset($rowIndexes[$delta['check_public_id']])) {
                ContractError::ReportRevision->fail(BatchView::amendmentConflict($batch, $latest));
            }
        }
        usort(
            $deltas,
            static fn(array $a, array $b) => (
                $rowIndexes[$a['check_public_id']] <=> $rowIndexes[$b['check_public_id']] ?: strcmp(
                    $a['field'],
                    $b['field'],
                )
            ),
        );
        $completed = [];
        foreach ($deltas as $delta) {
            $index = $rowIndexes[$delta['check_public_id']] - 1;
            $row = $manifest['rows'][$index];
            $field = $delta['field'];
            $purpose = $field === 'purpose';
            $before = $purpose ? array_intersect_key($row, array_flip(CheckValues::PURPOSE)) : $row[$field];
            if (CanonicalJson::encode($delta['before']) !== CanonicalJson::encode($before)) {
                ContractError::ReportRevision->fail(BatchView::amendmentConflict($batch, $latest));
            }
            $after = $delta['after'];
            if ($purpose) {
                $choice = CheckValues::purposeChoice($after);
                $category = $choice['purpose_category_id'] === null
                    ? null
                    : CheckRecords::category(
                        $choice['purpose_category_id'],
                        active: $choice['purpose_category_id'] !== $before['purpose_category_id'],
                    );
                $after = CheckValues::purpose($category, $choice['custom_purpose']);
            }
            if (CanonicalJson::encode($before) === CanonicalJson::encode($after)) {
                \App\CheckCollect\Data\Input::invalid('deltas');
            }
            $row = $purpose ? array_replace($row, $after) : [...$row, $field => $after];
            $row['divergence'] = Manifest::divergence($row);
            $manifest['rows'][$index] = $row;
            $completed[] = [
                ...$delta,
                'after' => $after,
                'reason' => $input->reason,
                'staff_public_id' => strtoupper($actor->public_id),
                'amended_at' => $generatedAt,
            ];
        }
        $manifest['batch'] = [
            ...$manifest['batch'],
            'kind' => 'amended',
            'base_report_revision' => $latest->report_revision,
            'report_revision' => self::nextRevision($batch),
            'generated_at' => $generatedAt,
        ];
        $manifest['amendments'] = [...$manifest['amendments'], ...$completed];
        $manifest['totals'] = Manifest::totals($manifest['rows']);

        return [new CanonicalDocument($manifest), $completed];
    }

    /** @param list<array<string, mixed>> $deltas */
    public static function publish(
        Batch $batch,
        User $actor,
        CanonicalDocument $document,
        PrivateFile $pdf,
        array $deltas = [],
    ): int {
        $header = $document->jsonSerialize()['batch'];
        $revision = (int) $header['report_revision'];
        foreach ($deltas as $index => $delta) {
            $check = Check::query()
                ->where('public_id', $delta['check_public_id'])
                ->where('batch_id', $batch->id)
                ->firstOrFail();
            DB::table('batch_amendments')->insert([
                'batch_id' => $batch->id,
                'report_revision' => $revision,
                'position' => $index + 1,
                'check_id' => $check->id,
                'field' => $delta['field'],
                'before_json' => CanonicalJson::encode($delta['before']),
                'after_json' => CanonicalJson::encode($delta['after']),
                'reason' => $delta['reason'],
                'amended_by' => $actor->id,
                'amended_at' => $delta['amended_at'],
            ]);
        }
        DB::table('batch_reports')->insert([
            'batch_id' => $batch->id,
            'report_revision' => $revision,
            'kind' => $header['kind'],
            'base_report_revision' => $header['base_report_revision'],
            'manifest' => $document->bytes,
            'manifest_sha256' => $document->sha256,
            'pdf_path' => $pdf->path,
            'pdf_sha256' => $pdf->sha256,
            'generated_at' => $header['generated_at'],
        ]);

        return $revision;
    }

    public static function handover(Batch $batch, User $actor, BatchReport $report, string $kind, string $now): void
    {
        $confirmation = CheckEvidence::intent('handover');
        DB::table('batch_handovers')->insert([
            'batch_id' => $batch->id,
            'report_revision' => $report->report_revision,
            'kind' => $kind,
            'submitted_by' => $actor->id,
            'submitted_at' => $now,
            'confirmation_text_zh' => $confirmation['zh'],
            'confirmation_text_en' => $confirmation['en'],
        ]);
    }
}
