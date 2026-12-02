<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\Data\CheckView;
use App\Enums\BatchStatus;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\Verification;
use App\Models\Batch;
use App\Models\Check;
use App\Models\Location;
use App\Models\PurposeCategory;
use Illuminate\Support\Facades\DB;

final class BatchPageOptions
{
    /** @return array<int, string> */
    public static function handoverNames(Batch $batch): array
    {
        return DB::table('batch_handovers')
            ->join('users', 'users.id', '=', 'batch_handovers.submitted_by')
            ->where('batch_handovers.batch_id', $batch->id)
            ->pluck('users.name', 'batch_handovers.report_revision')
            ->all();
    }

    /** @return array<string, mixed> Page controls only. Batch DTOs stay unchanged. */
    public static function controls(Batch $batch, bool $amend): array
    {
        $open = $batch->status === BatchStatus::Open;

        return [
            'location' => Location::query()->findOrFail($batch->location_id)->name,
            'candidates' => $open
                ? Check::query()
                    ->where('location_id', $batch->location_id)
                    ->whereNull('batch_id')
                    ->where('status', CheckStatus::Accepted->value)
                    ->where('custody', Custody::Received->value)
                    ->where('verification', Verification::Verified->value)
                    ->orderBy('check_number_sort')
                    ->orderBy('public_id')
                    ->get(['public_id', 'revision', 'member_name', 'payer_name', 'check_number'])
                    ->toArray()
                : [],
            'destinations' => $open
                ? Batch::query()
                    ->where('location_id', $batch->location_id)
                    ->where('status', BatchStatus::Open->value)
                    ->where('id', '!=', $batch->id)
                    ->orderBy('title')
                    ->orderBy('code')
                    ->get(['public_id', 'title', 'code', 'revision'])
                    ->toArray()
                : [],
            'purposes' => $amend
                ? PurposeCategory::query()
                    ->where('active', true)
                    ->orderBy('sort')
                    ->orderBy('public_id')
                    ->get()
                    ->map(CheckView::category(...))
                    ->all()
                : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function locations(bool $secretary = false): array
    {
        $locations = Location::query();
        if ($secretary) {
            $locations->whereIn(
                'id',
                Batch::query()->where('status', BatchStatus::Submitted->value)->select('location_id'),
            );
        }

        return $locations->orderBy('name')->orderBy('public_id')->get(['public_id', 'name', 'active'])->toArray();
    }
}
