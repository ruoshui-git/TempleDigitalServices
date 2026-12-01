<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\Data\CanonicalDocument;
use App\CheckCollect\Data\CheckFormat;
use App\CheckCollect\Data\CheckValues;
use App\CheckCollect\Data\Input;
use App\Enums\EvidenceKind;
use App\Models\Check;
use App\Models\CheckVersion;
use App\Models\Evidence;
use App\Models\User;
use App\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Verification and construction share the evidence tuple contract.
// @mago-expect lint:cyclomatic-complexity
final class CheckEvidence
{
    public static function ownEvidence(Check $check, ?int $version = null): ?Evidence
    {
        return Evidence::query()
            ->where('check_id', $check->id)
            ->where('version', $version ?? $check->current_version)
            ->first();
    }

    public static function complete(Check $check): bool
    {
        $evidence = self::ownEvidence($check);
        if (
            $evidence === null
            || $evidence->id !== $check->current_evidence_id
            || $evidence->superseded_at !== null
            || !hash_equals($evidence->review_digest, hash('sha256', $evidence->payload))
        ) {
            return false;
        }
        $payload = json_decode($evidence->payload, true, flags: JSON_THROW_ON_ERROR);

        return (
            ($payload['check_public_id'] ?? null) === $check->public_id
            && ($payload['check_version'] ?? null) === $evidence->version
            && ($payload['kind'] ?? null) === $evidence->type->value
            && CanonicalJson::encode($payload['images'] ?? null) === CanonicalJson::encode(CheckVersions::hashes(
                $check,
                $evidence->version,
            ))
        );
    }

    public static function acknowledgment(Check $check, CheckVersion $version, ?User $staff = null): CanonicalDocument
    {
        $data = CheckVersions::values($version);
        foreach (['member_name', 'check_number', 'check_date', 'amount_cents'] as $field) {
            if (($data[$field] ?? null) === null) {
                Input::invalid($field);
            }
        }
        $category = isset($data['purpose_category_id'])
            ? CheckRecords::category((string) $data['purpose_category_id'])
            : null;
        $purpose = CheckValues::purpose(
            $category,
            isset($data['custom_purpose']) ? (string) $data['custom_purpose'] : null,
        );
        CheckVersions::checkPhotos($check, $version->version);
        $actor = $staff === null ? 'member' : 'staff';
        $intent = [
            'key' => $staff === null ? 'cc.member.acknowledge' : 'cc.staff.attest',
            ...self::intent($actor),
        ];
        $payload = [
            'kind' => $staff === null ? EvidenceKind::MemberAck->value : EvidenceKind::StaffAttestation->value,
            'check_public_id' => $check->public_id,
            'check_version' => $version->version,
            'member_name' => $data['member_name'],
            'payer_name' => $data['payer_name'],
            'check_number' => $data['check_number'],
            'check_date' => $data['check_date'],
            'amount_cents' => $data['amount_cents'],
            'amount_display' => '$' . CheckFormat::decimal((int) $data['amount_cents']),
            ...$purpose,
            'images' => CheckVersions::hashes($check, $version->version),
            'intent' => $intent,
        ];
        if ($staff !== null) {
            $payload['staff_public_id'] = strtoupper($staff->public_id);
        }

        return new CanonicalDocument($payload);
    }

    /** @return array{zh: string, en: string} */
    public static function intent(string $name): array
    {
        $key = 'check_collect.intents.' . $name;

        return ['zh' => (string) __($key, locale: 'zh_CN'), 'en' => (string) __($key, locale: 'en')];
    }

    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public static function evidence(
        Check $check,
        CheckVersion $version,
        CanonicalDocument $document,
        ?User $staff,
        ?string $signaturePath = null,
        ?string $signatureHash = null,
    ): int {
        return (int) DB::table('evidence')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'check_id' => $check->id,
            'version' => $version->version,
            'type' => $staff === null ? EvidenceKind::MemberAck->value : EvidenceKind::StaffAttestation->value,
            'review_digest' => $document->sha256,
            'payload' => $document->bytes,
            'signature_path' => $signaturePath,
            'signature_sha256' => $signatureHash,
            'signed_at' => Input::now(),
            'attested_by' => $staff?->id,
        ]);
    }
}
