<?php

namespace App\CheckCollect\Data;

use App\CheckCollect\ContractError;
use App\CheckCollect\Services\CheckEvidence;
use App\CheckCollect\Services\CheckRecords;
use App\CheckCollect\Services\CheckVersions;
use App\Enums\ReportKind;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\Check;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Support\CanonicalJson;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

final class Manifest
{
    public static function original(Batch $batch, int $revision, string $generatedAt): CanonicalDocument
    {
        $location = Location::query()->findOrFail($batch->location_id);
        $rows = [];
        foreach (self::members($batch) as $check) {
            $version = $check->current_version ?? throw new LogicException(
                'A report requires an owned current version.',
            );
            $evidence = CheckEvidence::ownEvidence($check);
            if (!CheckRecords::eligible($check) || $evidence === null) {
                ContractError::Transition->fail();
            }
            CheckVersions::checkPhotos($check, $version);
            $purpose = CheckValues::purpose(
                $check->purpose_category_id === null
                    ? null
                    : PurposeCategory::query()->find($check->purpose_category_id),
                $check->custom_purpose,
            );
            $row = [
                'seq' => count($rows) + 1,
                'check_public_id' => $check->public_id,
                'check_version' => $version,
                'member_name' => $check->member_name,
                'payer_name' => $check->payer_name,
                'check_number' => $check->check_number,
                'check_date' => $check->check_date,
                'amount_cents' => $check->amount_cents,
                ...$purpose,
                'notes' => $check->notes,
                'evidence' => CheckView::evidence($evidence),
                'images' => CheckVersions::hashes($check, $version),
                'acknowledgment_sha256' => $evidence->review_digest,
            ];
            $row['divergence'] = self::divergence($row);
            $rows[] = $row;
        }

        return new CanonicalDocument([
            'schema_version' => 1,
            'batch' => [
                'public_id' => $batch->public_id,
                'code' => $batch->code,
                'title' => $batch->title,
                'report_heading' => $batch->report_heading,
                'notes' => $batch->notes,
                'location' => ['public_id' => $location->public_id, 'name' => $location->name],
                'report_revision' => $revision,
                'kind' => ReportKind::Original->value,
                'base_report_revision' => null,
                'generated_at' => $generatedAt,
            ],
            'rows' => $rows,
            'totals' => self::totals($rows),
            'amendments' => [],
        ]);
    }

    /** @return Collection<int, Check> */
    public static function members(Batch $batch): Collection
    {
        return Check::query()
            ->where('batch_id', $batch->id)
            ->orderByRaw('check_number_sort IS NULL')
            ->orderBy('check_number_sort')
            ->orderBy('public_id')
            ->get();
    }

    /** @return array<string, mixed> */
    public static function read(BatchReport $report): array
    {
        if (!hash_equals($report->manifest_sha256, hash('sha256', $report->manifest))) {
            ContractError::ReportRevision->fail();
        }

        return json_decode($report->manifest, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, mixed>> $rows
     * @return array{count: int, amount_cents: int, date_from: ?string, date_to: ?string}
     */
    public static function totals(array $rows): array
    {
        $amount = 0;
        $dates = [];
        foreach ($rows as $row) {
            $amount += (int) $row['amount_cents'];
            if (is_string($row['check_date'])) {
                $dates[] = $row['check_date'];
            }
        }

        return [
            'count' => count($rows),
            'amount_cents' => $amount,
            'date_from' => $dates === [] ? null : min($dates),
            'date_to' => $dates === [] ? null : max($dates),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{amount: bool, purpose: bool}
     */
    public static function divergence(array $row): array
    {
        $signed = $row['evidence']['payload'];
        $keys = array_flip(CheckValues::PURPOSE);
        $displayPurpose = array_intersect_key($row, $keys);
        $evidencePurpose = array_intersect_key($signed, $keys);

        return [
            'amount' => $row['amount_cents'] !== $signed['amount_cents'],
            'purpose' => CanonicalJson::encode($displayPurpose) !== CanonicalJson::encode($evidencePurpose),
        ];
    }
}
