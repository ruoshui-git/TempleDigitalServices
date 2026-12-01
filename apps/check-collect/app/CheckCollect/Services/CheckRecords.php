<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckFormat;
use App\CheckCollect\Data\Input;
use App\Enums\BatchStatus;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\Verification;
use App\Enums\VersionStatus;
use App\Models\Batch;
use App\Models\Check;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use Illuminate\Support\Facades\DB;
use LogicException;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class CheckRecords
{
    /** @param array<string, int|string|null> $values */
    public static function create(
        Location $location,
        User|string $actor,
        string $publicId,
        array $values,
        ?Check $predecessor,
    ): Check {
        $staff = $actor instanceof User;
        $id = (int) DB::table('checks')->insertGetId([
            'public_id' => $publicId,
            'location_id' => $location->id,
            'source' => $staff ? 'staff' : 'member',
            'created_by_user_id' => $staff ? $actor->id : null,
            'created_at' => Input::now(),
            'status' => $staff ? 'submitted' : 'draft',
            'custody' => Custody::NotReceived->value,
            'verification' => Verification::Unverified->value,
            'front_required' => $location->front_required,
            'back_required' => $location->back_required,
            'replaces_check_id' => $predecessor?->id,
            'revision' => 1,
            ...self::projection($values),
        ]);
        CheckVersions::insertVersion($id, 1, VersionStatus::Current, $values, $actor);
        DB::table('checks')->where('id', $id)->update(['current_version' => 1]);

        return Check::query()->findOrFail($id);
    }

    /**
     * @param array<string, int|string|null> $values
     * @return array<string, int|string|null>
     */
    public static function projection(array $values): array
    {
        $number = $values['check_number'] ?? null;
        $category = $values['purpose_category_id'] ?? null;
        if (is_string($number)) {
            $values['check_number_sort'] = CheckFormat::numberSort($number);
        }
        if (is_string($category)) {
            $values['purpose_category_id'] = self::category($category)->id;
        }

        return $values;
    }

    public static function category(string $publicId, bool $active = false): PurposeCategory
    {
        $query = PurposeCategory::query()->where('public_id', $publicId);
        if ($active) {
            $query->where('active', true);
        }

        return $query->first() ?? Input::invalid('purpose_category_id');
    }

    /** @param array<string, int|string|null> $changes */
    public static function update(Check $check, array $changes): Check
    {
        DB::table('checks')
            ->where('id', $check->id)
            ->update([...$changes, 'revision' => $check->revision + 1]);

        return Check::query()->findOrFail($check->id);
    }

    public static function freezeGuard(Check $check): void
    {
        $state = CheckCollectPolicy::batchStatus($check);
        if ($state !== null && $state !== BatchStatus::Open) {
            ContractError::BatchFrozen->fail();
        }
    }

    public static function detach(Check $check, User $actor): void
    {
        if ($check->batch_id !== null) {
            $batch = Batch::query()->findOrFail($check->batch_id);
            if ($batch->status !== BatchStatus::Open) {
                throw new LogicException('A batch must be open before detaching a check.');
            }
            DB::table('batches')->where('id', $batch->id)->increment('revision');
            History::audit($actor, 'batch', $batch->public_id, 'membership', ['revision' => $batch->revision + 1]);
        }
    }

    /** @param array<string, int|string|null> $data
     * @return array{possible_duplicate_of_id: ?int, duplicate_dismissed_by: ?int}
     */
    public static function duplicate(Check $check, array $data = []): array
    {
        $criteria = [
            'check_number' => $check->check_number,
            'amount_cents' => $check->amount_cents,
            'check_date' => $check->check_date,
        ];
        $actual = array_replace($criteria, array_intersect_key($data, $criteria));
        $match = Check::query()
            ->where('location_id', $check->location_id)
            ->where($actual)
            ->where('id', '!=', $check->id)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->orderBy('created_at')
            ->orderBy('public_id')
            ->first();
        $id = $match?->id;

        return [
            'possible_duplicate_of_id' => $id,
            'duplicate_dismissed_by' =>
                $id !== null && $id === $check->possible_duplicate_of_id && $actual === $criteria
                    ? $check->duplicate_dismissed_by
                    : null,
        ];
    }

    public static function eligible(Check $check): bool
    {
        return (
            $check->custody === Custody::Received
            && $check->verification === Verification::Verified
            && $check->current_evidence_id !== null
            && CheckEvidence::complete($check)
        );
    }

    public static function closed(Check $predecessor): bool
    {
        return (
            $predecessor->status === CheckStatus::Returned
            && $predecessor->custody === Custody::ReturnedToMember
            || $predecessor->status === CheckStatus::Cancelled
            && $predecessor->custody === Custody::NotReceived
        );
    }

    public static function successorGuard(Check $predecessor, bool $issuedGrant): void
    {
        $successors = Check::query()->where('replaces_check_id', $predecessor->id);
        if (
            (clone $successors)->where('status', '!=', CheckStatus::Cancelled->value)->exists()
            || $predecessor->status !== CheckStatus::ReplacementRequired
            && (
                !self::closed($predecessor)
                || !$issuedGrant && !$successors->where('status', CheckStatus::Cancelled->value)->exists()
            )
        ) {
            ContractError::Successor->fail();
        }
    }
}
