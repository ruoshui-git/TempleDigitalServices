<?php

namespace Database\Seeders;

use App\CheckCollect\Data\AmendmentInput;
use App\CheckCollect\Data\BatchInput;
use App\CheckCollect\Data\HandoverInput;
use App\CheckCollect\Fixtures\DemoDataset;
use App\CheckCollect\Reports\ReportDocument;
use App\CheckCollect\Services\BatchPublication;
use App\CheckCollect\Services\BatchTransitions;
use App\Models\Batch;
use App\Models\Check;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Date;

final readonly class DemoBatches
{
    public function __construct(
        private BatchPublication $publication,
        private ReportDocument $document,
        private BatchTransitions $transitions,
    ) {}

    public function create(DemoDataset $dataset, string $key, User $collector, Location $location): Batch
    {
        $sample = $dataset->batches[$key];

        return $this->transitions->create($collector, BatchInput::from([
            'title' => $sample['title'],
            'report_heading' => $sample['report_heading'],
            'notes' => '演示 · 仅含虚构支票',
            'location_public_id' => $location->public_id,
        ]));
    }

    public function seed(DemoDataset $dataset, User $collector, User $admin, Batch $baseline, DemoChecks $checks): void
    {
        $location = Location::query()->findOrFail($baseline->location_id);
        $bulk = [];
        for ($number = 1; $number <= DemoDataset::BULK_ROWS; $number++) {
            $date = $dataset->bulk($number)['check_date'];
            $bulk[$number] = Date::withTestNow($date . ' 15:00:00 UTC', static fn() => $checks->bulk($number));
        }

        Date::withTestNow(DemoDataset::FIRST_DAY . ' 17:00:00 UTC', function () use (
            $dataset,
            $collector,
            $location,
            $bulk,
        ): void {
            $open = $this->create($dataset, 'same_day_open', $collector, $location);
            $this->addChecks($dataset, 'same_day_open', $collector, $open, $bulk);
        });

        Date::withTestNow(DemoDataset::SECOND_DAY . ' 16:00:00 UTC', function () use (
            $dataset,
            $collector,
            $admin,
            $location,
            $baseline,
            $bulk,
        ): void {
            $multiDay = $this->create($dataset, 'multi_day_prepared', $collector, $location);
            $multiDay = $this->addChecks($dataset, 'multi_day_prepared', $collector, $multiDay, $bulk);
            $this->prepare($collector, $multiDay, 'multi-day');

            $this->seedHandedOverAmendment($dataset, $collector, $admin, $location, $bulk);

            $baseline = $this->addChecks($dataset, 'baseline', $collector, $baseline, $bulk);
            $this->prepare($collector, $baseline, 'baseline-initial');
            $this->transitions->reopen(
                $collector,
                $baseline->public_id,
                $baseline->refresh()->revision,
                '演示 · 核对后重新打印移交清单',
            );
        });

        Date::withTestNow(DemoDataset::HANDOVER_DAY . ' 16:00:00 UTC', function () use (
            $dataset,
            $collector,
            $admin,
            $baseline,
            $bulk,
        ): void {
            $this->prepare($collector, $baseline->refresh(), 'baseline-revised');
            $this->submit($collector, $baseline->refresh(), 'baseline', 2);
            // Leave the new report waiting for its signed paper handover.
            $this->amend($admin, $baseline, $bulk[$dataset->batches['baseline']['first']], 2);
        });
    }

    /** @param array<int, Check> $bulk */
    private function seedHandedOverAmendment(
        DemoDataset $dataset,
        User $collector,
        User $admin,
        Location $location,
        array $bulk,
    ): void {
        $submitted = $this->create($dataset, 'amended_submitted', $collector, $location);
        $submitted = $this->addChecks($dataset, 'amended_submitted', $collector, $submitted, $bulk);
        $this->prepare($collector, $submitted, 'weekend');
        $this->submit($collector, $submitted->refresh(), 'weekend', 1);
        $this->amend($admin, $submitted, $bulk[$dataset->batches['amended_submitted']['first']], 1);
        $this->publication->handover(
            $collector,
            $submitted->public_id,
            2,
            HandoverInput::from([
                'selected_revision' => 2,
                'confirmation' => true,
            ]),
            'demo-handover-weekend-2',
        );
    }

    /** @param array<int, Check> $bulk */
    private function addChecks(DemoDataset $dataset, string $key, User $collector, Batch $batch, array $bulk): Batch
    {
        $sample = $dataset->batches[$key];
        for ($number = $sample['first']; $number <= $sample['last']; $number++) {
            $check = $bulk[$number];
            $batch = $this->transitions->add(
                $collector,
                $batch->public_id,
                $batch->revision,
                $check->public_id,
                $check->revision,
            );
        }

        return $batch;
    }

    private function prepare(User $collector, Batch $batch, string $key): void
    {
        $this->publication->prepare(
            $collector,
            $batch->public_id,
            $batch->revision,
            'demo-prepare-' . $key,
            $this->document->render(...),
        );
    }

    private function submit(User $collector, Batch $batch, string $key, int $reportRevision): void
    {
        $this->publication->submit(
            $collector,
            $batch->public_id,
            HandoverInput::from([
                'expected_revision' => $batch->revision,
                'selected_revision' => $reportRevision,
                'confirmation' => true,
            ], initial: true),
            'demo-submit-' . $key . '-' . $reportRevision,
        );
    }

    private function amend(User $admin, Batch $batch, Check $check, int $base): void
    {
        $this->publication->amend(
            $admin,
            $batch->public_id,
            AmendmentInput::from([
                'expected_base_revision' => $base,
                'reason' => '演示 · 补记纸质移交清单核对情况',
                'deltas' => [[
                    'check_public_id' => $check->public_id,
                    'field' => 'notes',
                    'before' => null,
                    'after' => '演示 · 已复核纸质清单',
                ]],
            ]),
            'demo-amend-notes-' . $base,
            $this->document->render(...),
        );
    }
}
