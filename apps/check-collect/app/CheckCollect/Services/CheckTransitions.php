<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckValues;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\QuickEntryInput;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\Verification;
use App\Models\Check;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:kan-defect
// @mago-expect lint:too-many-methods
final class CheckTransitions
{
    public static function guarded(User $actor, string $id, int $revision): Check
    {
        $check = CheckCollectPolicy::check($actor, $id);
        if ($check->revision !== $revision) {
            ContractError::StaleRevision->fail(CheckView::detail($check));
        }
        CheckRecords::freezeGuard($check);

        return $check;
    }

    public function transition(User $actor, string $id, int $revision, mixed $input): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $input): Check {
            $check = self::guarded($actor, $id, $revision);
            $action = Input::object($input, ['action'], ['reason', 'fields'])['action'];
            $allowed = self::allowedStates($action);
            if (!in_array($check->status, $allowed, true)) {
                ContractError::Transition->fail();
            }
            $reason = null;
            $fields = null;
            if ($action === 'accept') {
                Input::object($input, ['action']);
            } else {
                $keys = $action === 'require_correction' ? ['action', 'reason', 'fields'] : ['action', 'reason'];
                $parsed = Input::object($input, $keys);
                $reason = Input::text($parsed['reason'], 'reason', 500);
                $fields = $action === 'require_correction' ? self::materialFields($parsed['fields']) : null;
            }
            if (
                $action === 'return' && $check->custody !== Custody::Received
                || $action === 'cancel' && $check->custody !== Custody::NotReceived
            ) {
                ContractError::Transition->fail();
            }
            $changed = match ($action) {
                'accept' => self::acceptance($check, $actor),
                'hold' => ['status' => 'on_hold', 'batch_id' => null],
                'require_correction' => ['status' => 'correction_required'],
                'require_replacement' => ['status' => 'replacement_required'],
                'return' => ['status' => 'returned', 'custody' => 'returned_to_member'],
                'cancel' => ['status' => 'cancelled'],
                default => Input::invalid('action'),
            };
            if ($action === 'hold') {
                CheckRecords::detach($check, $actor);
            }
            if (in_array($action, ['require_replacement', 'return', 'cancel'], true)) {
                $pending = CheckVersions::pending($check);
                if ($pending !== null) {
                    CheckVersions::supersede($pending, (string) $reason);
                }
                MemberCredentials::revokeEditing($check);
            }
            $changedCheck = CheckRecords::update($check, $changed);
            History::check($changedCheck, $actor, (string) $action, $reason, $fields);

            return $changedCheck;
        });
    }

    /** @return list<CheckStatus> */
    private static function allowedStates(mixed $action): array
    {
        return match ($action) {
            'accept', 'require_correction' => [CheckStatus::Submitted, CheckStatus::OnHold],
            'hold' => [CheckStatus::Submitted, CheckStatus::Accepted],
            'require_replacement' => [CheckStatus::Submitted, CheckStatus::OnHold, CheckStatus::CorrectionRequired],
            'return' => [
                CheckStatus::Submitted,
                CheckStatus::OnHold,
                CheckStatus::CorrectionRequired,
                CheckStatus::ReplacementRequired,
            ],
            'cancel' => [
                CheckStatus::Draft,
                CheckStatus::Submitted,
                CheckStatus::OnHold,
                CheckStatus::CorrectionRequired,
                CheckStatus::ReplacementRequired,
            ],
            default => Input::invalid('action'),
        };
    }

    /** @return list<string> */
    private static function materialFields(mixed $fields): array
    {
        if (!is_array($fields) || !array_is_list($fields) || $fields === []) {
            Input::invalid('fields');
        }
        $unique = [];
        foreach ($fields as $field) {
            if (
                !is_string($field)
                || !in_array($field, CheckValues::MATERIAL, true)
                || in_array($field, $unique, true)
            ) {
                Input::invalid('fields');
            }
            $unique[] = $field;
        }

        return $unique;
    }

    public function receive(User $actor, string $id, int $revision): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision): Check {
            $check = self::guarded($actor, $id, $revision);
            self::finalizedGuard($check);
            if ($check->custody !== Custody::NotReceived) {
                ContractError::Transition->fail();
            }

            return self::apply($check, $actor, 'receive', ['custody' => 'received']);
        });
    }

    public function verify(User $actor, string $id, int $revision, mixed $input): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $input): Check {
            $check = self::guarded($actor, $id, $revision);
            self::finalizedGuard($check);
            [$verification, $note] = QuickEntryInput::verification($input);
            if ($check->custody !== Custody::Received || $check->verification === $verification) {
                ContractError::Transition->fail();
            }
            $delta = ['verification' => $verification->value, 'verification_note' => $note, 'batch_id' => null];
            if ($check->status === CheckStatus::Accepted && $verification !== Verification::Verified) {
                $delta['status'] = 'on_hold';
            }
            CheckRecords::detach($check, $actor);

            return self::apply($check, $actor, 'verify', $delta, $note);
        });
    }

    public function dismissDuplicate(User $actor, string $id, int $revision, mixed $reason): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $reason): Check {
            $check = self::guarded($actor, $id, $revision);
            self::finalizedGuard($check);
            $duplicate = CheckRecords::duplicate($check);
            if ($duplicate['possible_duplicate_of_id'] === null || $duplicate['duplicate_dismissed_by'] !== null) {
                ContractError::Transition->fail();
            }
            $reason = Input::text($reason, 'reason', 500);

            return self::apply(
                $check,
                $actor,
                'dismiss_duplicate',
                [
                    ...$duplicate,
                    'duplicate_dismissed_by' => $actor->id,
                ],
                $reason,
            );
        });
    }

    public function editNotes(User $actor, string $id, int $revision, mixed $input): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $input): Check {
            $check = self::guarded($actor, $id, $revision);
            if ($check->status->isTerminal()) {
                ContractError::Transition->fail();
            }
            $changes = CheckValues::notes($input);
            CheckVersions::editVersion(CheckVersions::version($check), $changes);
            $pending = CheckVersions::pending($check);
            if ($pending !== null) {
                CheckVersions::editVersion($pending, $changes);
            }

            return self::apply($check, $actor, 'edit', $changes);
        });
    }

    /**
     * @param array<string, int|string|null> $changes
     * @param list<string>|null $fields
     */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public static function apply(
        Check $check,
        User|string $actor,
        string $action,
        array $changes,
        ?string $reason = null,
        ?array $fields = null,
    ): Check {
        $changed = CheckRecords::update($check, $changes);
        History::check($changed, $actor, $action, $reason, $fields);

        return $changed;
    }

    private static function finalizedGuard(Check $check): void
    {
        if ($check->status === CheckStatus::Draft || $check->status->isTerminal()) {
            ContractError::Transition->fail();
        }
    }

    /** @return array<string, string|int|null> */
    public static function acceptance(Check $check, User $actor): array
    {
        if (!CheckRecords::eligible($check)) {
            ContractError::Transition->fail();
        }
        CheckVersions::checkPhotos($check, (int) $check->current_version);
        $duplicates = CheckRecords::duplicate($check);
        if ($duplicates['possible_duplicate_of_id'] !== null && $duplicates['duplicate_dismissed_by'] === null) {
            ContractError::Duplicate->fail();
        }
        if (
            $check->replaces_check_id !== null
            && !CheckRecords::closed(Check::query()->findOrFail($check->replaces_check_id))
        ) {
            ContractError::Successor->fail();
        }

        return [
            ...$duplicates,
            'status' => 'accepted',
            'accepted_at' => Input::now(),
            'accepted_by' => $actor->id,
        ];
    }
}
