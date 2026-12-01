<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\BatchView;
use App\Models\Batch;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Idempotency;
use App\Support\IdempotencyOutcome;
use App\Support\IdempotencyReservation;
use App\Support\Tx;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

/** Resolves the current staff capability and exact scope before returning a result. */
// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class BatchReplay
{
    /**
     * @param array<string, mixed> $body
     */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public static function reserve(
        User $actor,
        string $id,
        string $action,
        #[SensitiveParameter]
        ?string $key,
        array $body,
        ?int $routeReport = null,
    ): IdempotencyReservation {
        if ($routeReport !== null && ($body['selected_revision'] ?? null) !== $routeReport) {
            $batch = self::authorize($actor, $id, $action, $routeReport);
            ContractError::ReportRevision->fail(BatchView::conflict($batch, $actor));
        }

        return Idempotency::reserve(
            [
                'principal_type' => 'staff',
                'principal_id' => strtoupper($actor->public_id),
                'action' => $action,
                'resource_public_id' => $id,
            ],
            $key,
            $body,
            static function (bool $replay, array $scope) use ($actor, $routeReport): null {
                $current = self::currentUser($actor);
                self::authorize($current, $scope['resource_public_id'], $scope['action'], $routeReport);

                return null;
            },
        );
    }

    private static function currentUser(User $actor): User
    {
        $current = User::query()->find($actor->id);
        if ($current === null || $current->public_id !== $actor->public_id) {
            ContractError::Auth->fail();
        }

        return CheckCollectPolicy::staff($current);
    }

    private static function authorize(User $actor, string $id, string $action, ?int $routeReport): Batch
    {
        if ($action === 'batch.amend') {
            return CheckCollectPolicy::amendment($actor, $id);
        }
        if ($action === 'batch.handover') {
            $batch = CheckCollectPolicy::handover($actor, $id);
            CheckCollectPolicy::report(
                $actor,
                $id,
                $routeReport ?? throw new LogicException('Missing report route revision.'),
            );

            return $batch;
        }
        $batch = CheckCollectPolicy::batch($actor, $id);
        CheckCollectPolicy::collector($actor);

        return $batch;
    }

    /** @return array<string, mixed> */
    public static function result(
        User $actor,
        string $id,
        string $action,
        IdempotencyOutcome $outcome,
        ?int $routeReport = null,
    ): array {
        return Tx::write(static function () use ($actor, $id, $action, $outcome, $routeReport): array {
            $actor = self::currentUser($actor);
            $batch = self::authorize($actor, $id, $action, $routeReport);
            if ($outcome->errorCode === 'E-VALIDATION') {
                $errors = [];
                foreach ($outcome->fields as $field) {
                    $errors[$field] = __('check_collect.invalid', ['attribute' => $field]);
                }
                throw ValidationException::withMessages($errors);
            }
            if ($outcome->errorCode !== null) {
                $error = ContractError::from($outcome->errorCode);
                $snapshot = match ($error) {
                    ContractError::ReportRevision, ContractError::StaleRevision => $action === 'batch.amend'
                        ? BatchView::amendmentConflict($batch, ReportRecords::latest($batch))
                        : BatchView::conflict($batch, $actor),
                    default => null,
                };
                $error->fail($snapshot);
            }
            if (
                ($outcome->reference->batch_public_id ?? null) !== $id
                || !is_int($outcome->reference->report_revision ?? null)
            ) {
                ContractError::Scope->fail();
            }
            $report = CheckCollectPolicy::report($actor, $id, $outcome->reference->report_revision);

            return (
                $action === 'batch.prepare'
                    ? ['batch' => BatchView::detail($batch, $actor), 'prepared_report' => BatchView::summary($report)]
                    : BatchView::report($batch, $report, $actor)
            );
        });
    }
}
