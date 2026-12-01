<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckValues;
use App\CheckCollect\Data\Input;
use App\Enums\CheckStatus;
use App\Enums\EvidenceKind;
use App\Enums\PhotoSide;
use App\Enums\Verification;
use App\Models\Check;
use App\Models\CheckVersion;
use App\Models\User;
use App\Support\Tx;
use SensitiveParameter;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:cyclomatic-complexity
final class CheckCorrections
{
    public function editPurpose(User $actor, string $id, int $revision, mixed $purpose, mixed $reason = null): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $purpose, $reason): Check {
            $check = CheckTransitions::guarded($actor, $id, $revision);
            [$target, $changes, $note] = self::materialTarget($check, $actor, $reason);
            $values = CheckValues::purposeChoice($purpose);
            self::activePurpose($values, $target);
            CheckVersions::editVersion($target, $values);
            if ($check->status === CheckStatus::Draft) {
                return CheckTransitions::apply($check, $actor, 'edit', CheckRecords::projection($values));
            }
            $action = $changes === [] ? 'stage' : 'require_correction';

            return CheckTransitions::apply($check, $actor, $action, $changes, $note, ['purpose']);
        });
    }

    public function stage(User $actor, string $id, int $revision, mixed $input): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $input): Check {
            $check = CheckTransitions::guarded($actor, $id, $revision);
            if ($check->status !== CheckStatus::CorrectionRequired) {
                ContractError::Transition->fail();
            }
            $values = CheckValues::staged($input);
            $target = CheckVersions::stage($check, $actor);
            self::activePurpose($values, $target);
            CheckVersions::editVersion($target, $values);

            return CheckTransitions::apply($check, $actor, 'stage', [], fields: self::fieldNames($values));
        });
    }

    public function promote(User $actor, string $id, int $revision, mixed $attestation): Check
    {
        return Tx::write(static function () use ($actor, $id, $revision, $attestation): Check {
            $check = CheckTransitions::guarded($actor, $id, $revision);
            if (
                $check->status !== CheckStatus::CorrectionRequired
                || CheckEvidence::ownEvidence($check)?->type !== EvidenceKind::StaffAttestation
            ) {
                ContractError::Transition->fail();
            }
            $pending = CheckVersions::pending($check) ?? ContractError::Transition->fail();
            Input::intent(Input::object($attestation, ['intent'])['intent'], 'attestation.intent');
            $newEvidence = CheckEvidence::evidence(
                $check,
                $pending,
                CheckEvidence::acknowledgment($check, $pending, $actor),
                $actor,
            );
            $check = self::installPromotion($check, $pending, $newEvidence, $actor, 'promote');
            MemberCredentials::revokeEditing($check);

            return $check;
        });
    }

    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public function photo(
        User $actor,
        string $id,
        int $revision,
        PhotoSide $side,
        #[SensitiveParameter]
        string $raw,
        mixed $reason = null,
    ): Check {
        $check = CheckTransitions::guarded($actor, $id, $revision);
        self::materialState($check);
        $photo = ImageContent::normalizePhoto($raw);

        return PrivateAssets::publish('images', $photo['bytes'], static function (string $path) use (
            $actor,
            $id,
            $revision,
            $side,
            $reason,
            $photo,
        ): Check {
            $check = CheckTransitions::guarded($actor, $id, $revision);
            [$target, $changes, $note] = self::materialTarget($check, $actor, $reason);
            CheckVersions::replacePhoto($target, $side, self::photoMetadata($photo, $path), $actor);

            return CheckTransitions::apply(
                $check,
                $actor,
                $changes === [] ? 'photo' : 'require_correction',
                $changes,
                $note,
                [
                    $side->value,
                ],
            );
        });
    }

    /**
     * @param array{width: int, height: int, bytes: string} $photo
     * @return array{path: string, sha256: string, width: int, height: int, bytes: int}
     */
    public static function photoMetadata(array $photo, string $path): array
    {
        return [
            'path' => $path,
            'sha256' => hash('sha256', $photo['bytes']),
            'width' => $photo['width'],
            'height' => $photo['height'],
            'bytes' => strlen($photo['bytes']),
        ];
    }

    /**
     * @param array<string, int|string|null> $values
     * @return list<string>
     */
    private static function fieldNames(array $values): array
    {
        $fields = [];
        foreach (array_keys($values) as $field) {
            $name = match ($field) {
                'purpose_category_id', 'custom_purpose' => 'purpose',
                'amount_cents' => 'amount',
                default => $field,
            };
            if (!in_array($name, $fields, true)) {
                $fields[] = $name;
            }
        }

        return $fields;
    }

    /** @param array<string, int|string|null> $values */
    public static function activePurpose(array $values, ?CheckVersion $target = null): void
    {
        $category = $values['purpose_category_id'] ?? null;
        if (
            is_string($category)
            && (
                $target === null
                || ($targetValues = CheckVersions::values($target))['purpose_category_id'] !== $category
            )
        ) {
            CheckRecords::category($category, active: true);
        }
    }

    /** @return array{CheckVersion, array<string, string>, ?string} */
    private static function materialTarget(Check $check, User $actor, mixed $reason): array
    {
        self::materialState($check);
        if ($check->status === CheckStatus::Draft) {
            return [CheckVersions::version($check), [], null];
        }
        if ($check->status === CheckStatus::CorrectionRequired) {
            return [CheckVersions::stage($check, $actor), [], Input::optionalText($reason, 'reason', 500)];
        }
        $note = Input::text($reason, 'reason', 500);

        return [CheckVersions::stage($check, $actor), ['status' => 'correction_required'], $note];
    }

    private static function materialState(Check $check): void
    {
        $allowed = [CheckStatus::Draft, CheckStatus::Submitted, CheckStatus::OnHold, CheckStatus::CorrectionRequired];
        if (!in_array($check->status, $allowed, true)) {
            ContractError::Transition->fail();
        }
    }

    public static function installPromotion(
        Check $check,
        CheckVersion $pending,
        int $newEvidence,
        User|string $actor,
        string $action,
    ): Check {
        $old = CheckVersions::version($check);
        $oldValues = CheckVersions::values($old);
        $nextValues = CheckVersions::values($pending);
        $compared = array_flip([
            'member_name',
            'payer_name',
            'check_number',
            'check_date',
            'amount_cents',
            'purpose_category_id',
            'custom_purpose',
        ]);
        $reset =
            array_intersect_key($oldValues, $compared) !== array_intersect_key($nextValues, $compared)
            || CheckVersions::hashes($check, $old->version) !== CheckVersions::hashes($check, $pending->version);
        CheckVersions::supersede($old, 'promoted');
        CheckVersions::activate($pending);
        $projection = CheckRecords::projection($nextValues);
        $changes = [
            ...$projection,
            ...CheckRecords::duplicate($check, $projection),
            'status' => 'submitted',
            'submitted_at' => Input::now(),
            'current_version' => $pending->version,
            'current_evidence_id' => $newEvidence,
        ];
        if ($reset) {
            $changes['verification'] = Verification::Unverified->value;
            $changes['verification_note'] = null;
        }

        return CheckTransitions::apply($check, $actor, $action, $changes);
    }
}
