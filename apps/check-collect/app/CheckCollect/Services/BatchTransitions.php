<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\BatchInput;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\Input;
use App\Enums\BatchStatus;
use App\Enums\CheckStatus;
use App\Enums\ReportKind;
use App\Models\Batch;
use App\Models\Check;
use App\Models\Location;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:too-many-methods
final class BatchTransitions
{
    public function create(User $actor, BatchInput $input): Batch
    {
        CheckCollectPolicy::collector($actor);

        return Tx::write(static function () use ($actor, $input): Batch {
            $location = Location::query()
                ->where('public_id', $input->location)
                ->where('active', true)
                ->first() ?? ContractError::Scope->fail();
            $id = (string) Str::ulid();
            $batchId = (int) DB::table('batches')->insertGetId([
                'public_id' => $id,
                'code' => self::nextCode(),
                'location_id' => $location->id,
                'status' => 'open',
                'revision' => 1,
                ...$input->fields(),
            ]);
            History::audit($actor, 'batch', $id, 'create', ['status' => 'open', 'revision' => 1]);

            return Batch::query()->findOrFail($batchId);
        });
    }

    private static function nextCode(): string
    {
        $prefix = 'B-' . now((string) config('app.display_timezone'))->format('Ymd') . '-';
        $lastSequence = DB::table('batches')
            ->whereRaw('code GLOB ?', [$prefix . '[0-9]*'])
            ->selectRaw('MAX(CAST(substr(code, ?) AS INTEGER)) AS last_sequence', [strlen($prefix) + 1])
            ->value('last_sequence');

        return sprintf('%s%02d', $prefix, (int) $lastSequence + 1);
    }

    public function edit(User $actor, string $id, int $revision, BatchInput $input): Batch
    {
        return Tx::write(static function () use ($actor, $id, $revision, $input): Batch {
            $batch = self::guarded($actor, $id, $revision);
            self::open($batch);

            return self::apply($batch, $actor, 'edit', $input->fields());
        });
    }

    public function add(User $actor, string $id, int $revision, string $checkId, int $checkRevision): Batch
    {
        return $this->membership($actor, $id, $revision, $checkId, $checkRevision, 'add')[0];
    }

    public function remove(User $actor, string $id, int $revision, string $checkId, int $checkRevision): Batch
    {
        return $this->membership($actor, $id, $revision, $checkId, $checkRevision, 'remove')[0];
    }

    /** @return array{source: Batch, destination: Batch} */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public function move(
        User $actor,
        string $id,
        int $revision,
        string $checkId,
        int $checkRevision,
        string $target,
        int $targetRevision,
    ): array {
        [$source, $destination] = $this->membership(
            $actor,
            $id,
            $revision,
            $checkId,
            $checkRevision,
            'move',
            $target,
            $targetRevision,
        );

        return ['source' => $source, 'destination' => $destination ?? ContractError::Scope->fail()];
    }

    /** @return array{Batch, ?Batch} */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    private function membership(
        User $actor,
        string $id,
        int $revision,
        string $checkId,
        int $checkRevision,
        string $action,
        ?string $target = null,
        ?int $targetRevision = null,
    ): array {
        return Tx::write(static function () use (
            $actor,
            $id,
            $revision,
            $checkId,
            $checkRevision,
            $action,
            $target,
            $targetRevision,
        ): array {
            $source = CheckCollectPolicy::batch($actor, $id);
            $check = CheckCollectPolicy::check($actor, $checkId);
            $destination = $target === null ? null : CheckCollectPolicy::batch($actor, $target);
            if (
                $source->revision !== $revision
                || $check->revision !== $checkRevision
                || $destination !== null && $destination->revision !== $targetRevision
            ) {
                ContractError::StaleRevision->fail(BatchView::conflict($source, $actor, $check, $destination));
            }
            self::open($source);
            CheckRecords::freezeGuard($check);
            if ($destination !== null) {
                self::open($destination);
            }
            self::checkMembership($check, $source, $destination, $action);
            CheckTransitions::apply($check, $actor, 'membership', [
                'batch_id' => match ($action) {
                    'add' => $source->id,
                    'move' => $destination?->id,
                    default => null,
                },
            ]);

            return [
                self::apply($source, $actor, 'membership', []),
                $destination === null ? null : self::apply($destination, $actor, 'membership', []),
            ];
        });
    }

    private static function checkMembership(Check $check, Batch $source, ?Batch $destination, string $action): void
    {
        if (
            $check->batch_id !== ($action === 'add' ? null : $source->id)
            || $check->status !== CheckStatus::Accepted
            || $check->location_id !== $source->location_id
            || $destination !== null
            && ($destination->location_id !== $check->location_id || $destination->id === $source->id)
            || $action !== 'remove' && !CheckRecords::eligible($check)
        ) {
            ContractError::Transition->fail();
        }
        if ($action !== 'remove') {
            CheckVersions::checkPhotos($check, (int) $check->current_version);
        }
    }

    public function reopen(User $actor, string $id, int $revision, mixed $reason): Batch
    {
        return Tx::write(static function () use ($actor, $id, $revision, $reason): Batch {
            $batch = self::guarded($actor, $id, $revision);
            if ($batch->status !== BatchStatus::Prepared) {
                ContractError::Transition->fail();
            }
            $reason = Input::text($reason, 'reason', 500);
            $original = BatchView::reports($batch, false)
                ->where('kind', ReportKind::Original->value)
                ->first() ?? ContractError::ReportRevision->fail(BatchView::conflict($batch, $actor));
            DB::table('batch_reports')
                ->where('batch_id', $batch->id)
                ->where('report_revision', $original->report_revision)
                ->update(['invalidated_at' => Input::now(), 'invalidation_reason' => $reason]);

            return self::apply(
                $batch,
                $actor,
                'reopen',
                ['status' => 'open', 'prepared_at' => null],
                $original->report_revision,
            );
        });
    }

    public static function guarded(User $actor, string $id, int $revision): Batch
    {
        $batch = CheckCollectPolicy::batch($actor, $id);
        CheckCollectPolicy::collector($actor);
        if ($batch->revision !== $revision) {
            ContractError::StaleRevision->fail(BatchView::conflict($batch, $actor));
        }

        return $batch;
    }

    public static function open(Batch $batch): void
    {
        if ($batch->status !== BatchStatus::Open) {
            ContractError::BatchFrozen->fail();
        }
    }

    /** @param array<string, mixed> $changes */
    public static function apply(Batch $batch, User $actor, string $action, array $changes, ?int $report = null): Batch
    {
        $revision = $batch->revision + 1;
        DB::table('batches')
            ->where('id', $batch->id)
            ->where('revision', $batch->revision)
            ->update([...$changes, 'revision' => $revision]);
        History::audit($actor, 'batch', $batch->public_id, $action, [
            'status' => $changes['status'] ?? $batch->status->value,
            'revision' => $revision,
            'report_revision' => $report,
        ]);

        return $batch->refresh();
    }
}
