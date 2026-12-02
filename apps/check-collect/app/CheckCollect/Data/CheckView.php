<?php

namespace App\CheckCollect\Data;

use App\CheckCollect\Services\CheckEvidence;
use App\CheckCollect\Services\CheckRecords;
use App\CheckCollect\Services\CheckVersions;
use App\Enums\BatchStatus;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\EvidenceKind;
use App\Enums\VersionStatus;
use App\Models\Batch;
use App\Models\Check;
use App\Models\CheckImage;
use App\Models\CheckVersion;
use App\Models\Evidence;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Locale;
use Illuminate\Support\Facades\DB;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
// @mago-expect lint:too-many-methods
final class CheckView
{
    /** @return array<string, mixed> */
    public static function row(Check $check): array
    {
        $category = $check->purpose_category_id === null
            ? null
            : PurposeCategory::query()->find($check->purpose_category_id);

        return [
            'public_id' => $check->public_id,
            'revision' => $check->revision,
            'source' => $check->source->value,
            'location_public_id' => Location::query()->findOrFail($check->location_id)->public_id,
            'status' => $check->status->value,
            'custody' => $check->custody->value,
            'verification' => $check->verification->value,
            'member_name' => $check->member_name,
            'payer_name' => $check->payer_name,
            'check_number' => $check->check_number,
            'check_date' => $check->check_date,
            'amount_cents' => $check->amount_cents,
            'purpose' =>
                $category === null && $check->custom_purpose === null
                    ? null
                    : [
                        'zh' => $category->name_zh ?? $check->custom_purpose,
                        'en' => $category->name_en ?? $check->custom_purpose,
                    ],
            'batch_public_id' => $check->batch_id === null ? null : Batch::query()->find($check->batch_id)?->public_id,
            'possible_duplicate_of_id' => self::publicCheckId($check->possible_duplicate_of_id),
            'duplicate_dismissed' => $check->duplicate_dismissed_by !== null,
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Check $check, int $page = 1, int $perPage = 25, bool $ascendingHistory = false): array
    {
        return [
            ...self::row($check),
            'verification_note' => $check->verification_note,
            'replaces_check_id' => self::publicCheckId($check->replaces_check_id),
            'required' => self::required($check),
            'submitted_at' => $check->submitted_at,
            'accepted_at' => $check->accepted_at,
            'accepted_by' => $check->accepted_by === null ? null : self::publicStaffId($check->accepted_by),
            'versions' => CheckVersion::query()
                ->where('check_id', $check->id)
                ->orderByDesc('version')
                ->get()
                ->map(static fn(CheckVersion $version) => [
                    'version' => $version->version,
                    'status' => $version->status->value,
                    'values' => CheckVersions::values($version),
                    'photos' => self::photos($check, $version->version, $version->status === VersionStatus::Superseded),
                    'evidence' => self::evidence(CheckEvidence::ownEvidence($check, $version->version)),
                    'created_at' => $version->created_at,
                ])
                ->all(),
            'history' => self::history($check, $page, $perPage, $ascendingHistory),
            'actions' => self::actions($check),
        ];
    }

    /** @return array<string, mixed> */
    public static function draft(Check $check, int $number, Locale $locale): array
    {
        $version = CheckVersions::version($check, $number);
        $values = CheckVersions::values($version);
        $stagedCustomPurpose = $version->status === VersionStatus::Pending ? $values['custom_purpose'] ?? null : null;
        $values['amount'] = $values['amount_cents'] === null
            ? null
            : CheckFormat::decimal((int) $values['amount_cents']);
        unset($values['amount_cents'], $values['staff_notes'], $values['custom_purpose']);

        return [
            'public_id' => $check->public_id,
            'check_version' => $number,
            'revision' => $check->revision,
            'locale' => $locale->value,
            'values' => $values,
            'staged_custom_purpose' => $stagedCustomPurpose,
            'purposes' => PurposeCategory::query()
                ->where(static fn($query) => $query->where('active', true)->orWhere(
                    'public_id',
                    $values['purpose_category_id'],
                ))
                ->orderBy('sort')
                ->orderBy('public_id')
                ->get()
                ->map(self::category(...))
                ->all(),
            'required' => self::required($check),
            'photos' => self::photos($check, $number),
        ];
    }

    /** @return array<string, mixed> */
    public static function category(PurposeCategory $purpose): array
    {
        return [
            'public_id' => $purpose->public_id,
            'name_zh' => $purpose->name_zh,
            'name_en' => $purpose->name_en,
            'active' => $purpose->active,
            'sort' => $purpose->sort,
        ];
    }

    /** @return array{reference: string, instructions: string} */
    public static function receipt(Check $check, Locale $locale): array
    {
        return [
            'reference' => $check->public_id,
            'instructions' => (string) __('check_collect.receipt', locale: $locale->laravel()),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function evidence(?Evidence $evidence): ?array
    {
        return (
            $evidence === null
                ? null
                : [
                    'public_id' => $evidence->public_id,
                    'type' => $evidence->type->value,
                    'signed_at' => $evidence->signed_at,
                    'review_digest' => $evidence->review_digest,
                    'payload' => json_decode($evidence->payload, true, flags: JSON_THROW_ON_ERROR),
                    'signature_sha256' => $evidence->signature_sha256,
                ]
        );
    }

    /** @return array{sha256: string, mime: string, width: int, height: int, bytes: int} */
    public static function photo(CheckImage $image): array
    {
        return [
            'sha256' => $image->sha256,
            'mime' => $image->mime,
            'width' => $image->width,
            'height' => $image->height,
            'bytes' => $image->bytes,
        ];
    }

    public static function publicStaffId(int $id): string
    {
        return strtoupper(User::query()->findOrFail($id)->public_id);
    }

    /** @return array{front: bool, back: bool} */
    private static function required(Check $check): array
    {
        return ['front' => $check->front_required, 'back' => $check->back_required];
    }

    /** @return array<string, mixed> */
    private static function photos(Check $check, int $version, bool $historical = false): array
    {
        $slots = ['front' => null, 'back' => null];
        $images = $historical
            ? CheckImage::query()
                ->where('check_id', $check->id)
                ->where('check_version', $version)
                ->orderByDesc('id')
                ->get()
            : CheckVersions::livePhotos($check, $version);
        foreach ($images as $image) {
            $slots[$image->side->value] ??= self::photo($image);
        }

        return $slots;
    }

    private static function publicCheckId(?int $id): ?string
    {
        return $id === null ? null : Check::query()->find($id)?->public_id;
    }

    /** @return array<string, mixed> */
    private static function history(Check $check, int $page, int $perPage, bool $ascending): array
    {
        $query = DB::table('check_events')
            ->join('audit_events', 'audit_events.id', '=', 'check_events.audit_event_id')
            ->where('check_id', $check->id)
            ->select(
                'audit_events.*',
                'check_events.seq',
                'check_events.affected_fields',
                'check_events.reason as private_reason',
            );
        $total = $query->count();
        $items = $query
            ->orderBy('seq', $ascending ? 'asc' : 'desc')
            ->forPage($page, $perPage)
            ->get()
            ->map(static fn(object $event) => [
                'seq' => $event->seq,
                'actor_type' => $event->actor_type,
                'actor_public_id' => $event->actor_id,
                'action' => $event->action,
                'subject_type' => $event->subject_type,
                'subject_public_id' => $event->subject_public_id,
                'changes' => json_decode($event->changes, flags: JSON_THROW_ON_ERROR),
                'reason_code' => $event->reason,
                'request_id' => $event->request_id,
                'created_at' => $event->created_at,
                'reason' => $event->private_reason,
                'affected_fields' => $event->affected_fields === null
                    ? null
                    : json_decode($event->affected_fields, true, flags: JSON_THROW_ON_ERROR),
            ])
            ->all();

        return ['items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => $total];
    }

    /** @return list<string> */
    private static function actions(Check $check): array
    {
        if (
            $check->status->isTerminal()
            || in_array(CheckCollectPolicy::batchStatus($check), [BatchStatus::Prepared, BatchStatus::Submitted], true)
        ) {
            return [];
        }
        $actions = ['edit_notes'];
        if ($check->status === CheckStatus::Draft) {
            return [...$actions, 'upload_photo', 'cancel'];
        }
        if ($check->custody === Custody::NotReceived) {
            $actions[] = 'receive';
        } elseif ($check->custody === Custody::Received) {
            $actions[] = 'verify';
        }
        if ($check->possible_duplicate_of_id !== null && $check->duplicate_dismissed_by === null) {
            $actions[] = 'dismiss_duplicate';
        }
        if ($check->status === CheckStatus::Accepted) {
            if ($check->batch_id === null && CheckRecords::eligible($check)) {
                $actions[] = 'assign_batch';
            }

            return [...$actions, 'hold'];
        }
        $actions[] = $check->custody === Custody::Received ? 'return' : 'cancel';
        $statusActions = match ($check->status) {
            CheckStatus::Submitted, CheckStatus::OnHold => [
                'require_correction',
                'require_replacement',
                'edit_purpose',
                'upload_photo',
                'accept',
            ],
            CheckStatus::CorrectionRequired => [
                'require_replacement',
                'edit_purpose',
                'upload_photo',
                'stage',
                'issue_grant',
            ],
            CheckStatus::ReplacementRequired => ['issue_grant'],
            default => [],
        };
        if ($check->status === CheckStatus::Submitted) {
            $statusActions[] = 'hold';
        }
        if (
            $check->status === CheckStatus::CorrectionRequired
            && CheckVersions::pending($check) !== null
            && CheckEvidence::ownEvidence($check)?->type === EvidenceKind::StaffAttestation
        ) {
            $statusActions[] = 'promote';
        }

        return [...$actions, ...$statusActions];
    }
}
