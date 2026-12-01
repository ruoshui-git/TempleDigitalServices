<?php

namespace App\CheckCollect\Data;

use App\CheckCollect\ContractError;
use App\Enums\BatchStatus;
use App\Enums\StaffRole;
use App\Models\Batch;
use App\Models\BatchHandover;
use App\Models\BatchReport;
use App\Models\Check;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class BatchView
{
    /** @return Builder<BatchReport> */
    public static function reports(Batch $batch, bool $includeInvalidated = true): Builder
    {
        $query = BatchReport::query()->where('batch_id', $batch->id)->orderByDesc('report_revision');
        if (!$includeInvalidated) {
            $query->whereNull('invalidated_at');
        }

        return $query;
    }

    public static function effective(Batch $batch): ?int
    {
        $revision = BatchHandover::query()->where('batch_id', $batch->id)->max('report_revision');

        return $revision === null ? null : (int) $revision;
    }

    /** @return array<string, mixed> */
    public static function summary(BatchReport $report): array
    {
        $handover = BatchHandover::query()
            ->where('batch_id', $report->batch_id)
            ->where('report_revision', $report->report_revision)
            ->first();

        return [
            'report_revision' => $report->report_revision,
            'kind' => $report->kind->value,
            'generated_at' => $report->generated_at,
            'manifest_sha256' => $report->manifest_sha256,
            'pdf_sha256' => $report->pdf_sha256,
            'invalidated_at' => $report->invalidated_at,
            'handover' => $handover === null
                ? null
                : [
                    'report_revision' => $handover->report_revision,
                    'submitted_at' => $handover->submitted_at,
                    'submitted_by' => CheckView::publicStaffId($handover->submitted_by),
                    'confirmation' => [
                        'zh' => $handover->confirmation_text_zh,
                        'en' => $handover->confirmation_text_en,
                    ],
                ],
        ];
    }

    /** @return array<string, mixed> */
    public static function report(Batch $batch, BatchReport $report, User $actor): array
    {
        return [
            'manifest' => Manifest::read($report),
            'report' => self::summary($report),
            'revisions' => self::reports($batch, $actor->role !== StaffRole::Secretary)
                ->get()
                ->map(self::summary(...))
                ->all(),
            'effective_revision' => self::effective($batch) ?? ContractError::ReportRevision->fail(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Batch $batch, User $actor): array
    {
        $checks = Manifest::members($batch)->map(CheckView::row(...))->all();
        $effective = self::effective($batch);
        $totals = Manifest::totals($checks);
        $reports = self::reports($batch, $actor->role !== StaffRole::Secretary)->get();
        if ($effective !== null) {
            $report = $reports->firstWhere('report_revision', $effective);
            if ($report !== null) {
                $totals = Manifest::read($report)['totals'];
            }
        }
        $actions = match ($batch->status) {
            BatchStatus::Open => ['edit', 'add', 'remove', 'move', 'prepare'],
            BatchStatus::Prepared => ['reopen', 'submit'],
            BatchStatus::Submitted => match ($actor->role) {
                StaffRole::Admin => ['amend'],
                StaffRole::Collector => ['handover'],
                StaffRole::Secretary => [],
            },
        };

        return [
            'public_id' => $batch->public_id,
            'code' => $batch->code,
            'title' => $batch->title,
            'report_heading' => $batch->report_heading,
            'notes' => $batch->notes,
            'location_public_id' => Location::query()->findOrFail($batch->location_id)->public_id,
            'status' => $batch->status->value,
            'revision' => $batch->revision,
            'totals' => $totals,
            'submitted_at' => $batch->submitted_at,
            'effective_revision' => $effective,
            'checks' => $checks,
            'reports' => $reports->map(self::summary(...))->all(),
            'actions' => $actions,
        ];
    }

    /** @return array<string, mixed> */
    public static function conflict(Batch $batch, User $actor, ?Check $check = null, ?Batch $destination = null): array
    {
        return [
            'batch' => self::detail($batch, $actor),
            'check' => $check === null ? null : CheckView::detail($check),
            'destination' => $destination === null ? null : self::detail($destination, $actor),
        ];
    }

    /** @return array{batch_public_id: string, latest_published_revision: int, manifest_sha256: string} */
    public static function amendmentConflict(Batch $batch, BatchReport $report): array
    {
        return [
            'batch_public_id' => $batch->public_id,
            'latest_published_revision' => $report->report_revision,
            'manifest_sha256' => $report->manifest_sha256,
        ];
    }
}
