<?php

namespace App\Policies;

use App\CheckCollect\ContractError;
use App\Enums\BatchStatus;
use App\Enums\StaffRole;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\Check;
use App\Models\User;

// Keep role and resource visibility checks adjacent.
// @mago-expect lint:cyclomatic-complexity
final class CheckCollectPolicy
{
    public static function staff(?User $user): User
    {
        if ($user === null || !$user->hasVerifiedEmail()) {
            ContractError::Auth->fail();
        }

        return $user;
    }

    public static function collector(?User $user): User
    {
        return self::role($user, StaffRole::Collector, StaffRole::Admin);
    }

    public static function admin(?User $user): User
    {
        return self::role($user, StaffRole::Admin);
    }

    public static function check(?User $user, string $publicId, bool $directFile = false): Check
    {
        $staff = self::staff($user);
        $check = Check::query()->where('public_id', $publicId)->first() ?? ContractError::Scope->fail();
        if (
            $directFile
            && ($staff->role === StaffRole::Secretary || self::batchStatus($check) === BatchStatus::Submitted)
        ) {
            ContractError::Scope->fail();
        }
        self::collector($staff);

        return $check;
    }

    public static function batch(?User $user, string $publicId, bool $secretaryPage = false): Batch
    {
        $staff = self::staff($user);
        $batch = Batch::query()->where('public_id', $publicId)->first() ?? ContractError::Scope->fail();
        if (($secretaryPage || $staff->role === StaffRole::Secretary) && $batch->status !== BatchStatus::Submitted) {
            ContractError::Scope->fail();
        }
        if ($secretaryPage) {
            self::role($staff, StaffRole::Secretary, StaffRole::Admin);
        }

        return $batch;
    }

    public static function amendment(?User $user, string $publicId): Batch
    {
        $batch = self::batch($user, $publicId);
        self::admin($user);

        return $batch;
    }

    public static function handover(?User $user, string $publicId): Batch
    {
        $batch = self::batch($user, $publicId);
        self::role($user, StaffRole::Collector);

        return $batch;
    }

    public static function report(?User $user, string $batchPublicId, int $revision): BatchReport
    {
        $batch = self::batch($user, $batchPublicId);
        $report = BatchReport::query()
            ->where('batch_id', $batch->id)
            ->where('report_revision', $revision)
            ->first() ?? ContractError::Scope->fail();
        if ($user?->role === StaffRole::Secretary && $report->invalidated_at !== null) {
            ContractError::Scope->fail();
        }

        return $report;
    }

    public static function batchStatus(Check $check): ?BatchStatus
    {
        return $check->batch_id === null ? null : Batch::query()->find($check->batch_id)?->status;
    }

    private static function role(?User $user, StaffRole ...$roles): User
    {
        $staff = self::staff($user);
        if (!in_array($staff->role, $roles, true)) {
            ContractError::Capability->fail();
        }

        return $staff;
    }
}
