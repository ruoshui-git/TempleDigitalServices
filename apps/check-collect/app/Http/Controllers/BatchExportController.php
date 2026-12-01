<?php

namespace App\Http\Controllers;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\Manifest;
use App\CheckCollect\Reports\BatchRequest;
use App\CheckCollect\Reports\ReportArchive;
use App\CheckCollect\Reports\ReportResponse;
use App\CheckCollect\Reports\ReportWorkbook;
use App\CheckCollect\Services\FileAccess;
use App\CheckCollect\Services\History;
use App\Enums\ReportKind;
use App\Models\BatchReport;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class BatchExportController
{
    public function __construct(
        private FileAccess $files,
        private ReportArchive $archive,
    ) {}

    public function print(Request $request, string $id, string $revision): Response
    {
        [$report, $manifest, $marker] = Tx::read(static function () use ($request, $id, $revision): array {
            $report = self::report($request, $id, $revision);
            $marker = match (true) {
                $report->invalidated_at !== null => __('batches.invalidated', [], 'zh_CN'),
                $report->kind === ReportKind::Amended && BatchView::summary($report)['handover'] === null => __(
                    'batches.pending',
                    [],
                    'zh_CN',
                ),
                default => null,
            };

            return [$report, Manifest::read($report), $marker];
        });

        return response()->view(
            'batches.print',
            [
                'manifest' => $manifest,
                'checksum' => $report->manifest_sha256,
                'marker' => $marker,
                'filename' => self::filename($id, $revision),
                'pdfDemo' => config('laravel-pdf.demo') === true,
            ],
            headers: ['Cache-Control' => ReportResponse::CACHE],
        );
    }

    public function pdf(Request $request, string $id, string $revision): Response
    {
        $file = $this->files->pdf($request->user(), BatchRequest::id($id), BatchRequest::revision($revision));

        return ReportResponse::file($request, $file, self::filename($id, $revision) . '.pdf');
    }

    public function xlsx(Request $request, string $id, string $revision): Response
    {
        $report = self::report($request, $id, $revision);
        $workbook = ReportWorkbook::build($report, Manifest::read($report));

        return ReportResponse::temporary(
            $request,
            $workbook,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::filename($id, $revision) . '.xlsx',
        );
    }

    public function archive(Request $request, string $id, string $revision): Response
    {
        $actor = CheckCollectPolicy::staff($request->user());
        $report = self::report($request, $id, $revision);
        Input::object(BatchRequest::json($request), []);
        $archive = $this->archive->build($actor, $report, Manifest::read($report));
        Tx::write(static function () use ($actor, $id, $report): void {
            $current = User::query()->where('public_id', $actor->public_id)->first();
            CheckCollectPolicy::report($current, $id, $report->report_revision);
            History::audit(CheckCollectPolicy::staff($current), 'batch', $id, 'archive', [
                'report_revision' => $report->report_revision,
            ]);
        });

        return ReportResponse::temporary(
            $request,
            $archive,
            'application/zip',
            self::filename($id, $revision) . '.zip',
        );
    }

    // Route parameters are independently validated parts of the exact manifest grant.
    // @mago-expect lint:excessive-parameter-list
    public function row(
        Request $request,
        string $id,
        string $revision,
        string $checkId,
        string $slot,
        string $sha256,
    ): Response {
        if (preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) {
            ContractError::Scope->fail();
        }
        $file = $this->files->row(
            $request->user(),
            BatchRequest::id($id),
            BatchRequest::revision($revision),
            BatchRequest::id($checkId),
            $slot,
            $sha256,
        );
        $extension = match ($slot) {
            'front', 'back' => 'jpg',
            'signature' => 'png',
            default => 'json',
        };

        return ReportResponse::file($request, $file, "{$checkId}-{$slot}.{$extension}");
    }

    private static function report(Request $request, string $id, string $revision): BatchReport
    {
        return CheckCollectPolicy::report($request->user(), BatchRequest::id($id), BatchRequest::revision($revision));
    }

    private static function filename(string $id, string $revision): string
    {
        return "batch-{$id}-r{$revision}";
    }
}
