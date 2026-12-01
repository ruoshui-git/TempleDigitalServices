<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\Manifest;
use App\CheckCollect\Data\PrivateFile;
use App\Enums\PhotoSide;
use App\Enums\VersionStatus;
use App\Models\Check;
use App\Models\CheckImage;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Locale;
use SensitiveParameter;

final class FileAccess
{
    public function memberPhoto(
        #[SensitiveParameter]
        string $token,
        string $checkId,
        PhotoSide $side,
        Locale $locale,
    ): PrivateFile {
        [, $check, $version] = MemberWorkflow::editing($token, $checkId, $locale);

        return self::checkFile($check, $version->version, $side->value, null);
    }

    public function direct(?User $actor, string $checkId, int $version, string $slot, ?string $hash = null): PrivateFile
    {
        return self::checkFile(CheckCollectPolicy::check($actor, $checkId, directFile: true), $version, $slot, $hash);
    }

    public function pdf(?User $actor, string $batchId, int $revision): PrivateFile
    {
        $report = CheckCollectPolicy::report($actor, $batchId, $revision);

        return new PrivateFile('application/pdf', $report->pdf_sha256, $report->pdf_path);
    }

    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    public function row(
        ?User $actor,
        string $batchId,
        int $revision,
        string $checkId,
        string $slot,
        string $hash,
    ): PrivateFile {
        $report = CheckCollectPolicy::report($actor, $batchId, $revision);
        foreach (Manifest::read($report)['rows'] as $row) {
            if ($row['check_public_id'] !== $checkId) {
                continue;
            }
            $permittedHash = match ($slot) {
                'front', 'back' => $row['images'][$slot],
                'acknowledgment' => $row['acknowledgment_sha256'],
                'signature' => $row['evidence']['signature_sha256'],
                default => null,
            };
            if (!is_string($permittedHash) || !hash_equals($permittedHash, $hash)) {
                break;
            }

            $check = Check::query()->where('public_id', $checkId)->first() ?? ContractError::Scope->fail();

            return self::checkFile($check, $row['check_version'], $slot, $hash);
        }
        ContractError::Scope->fail();
    }

    /** @return array<string, mixed> */
    public function secretary(?User $actor, string $batchId, ?int $revision = null): array
    {
        $batch = CheckCollectPolicy::batch($actor, $batchId, secretaryPage: true);
        $actor = CheckCollectPolicy::staff($actor);
        $revision ??= BatchView::effective($batch) ?? ContractError::Scope->fail();

        return BatchView::report($batch, CheckCollectPolicy::report($actor, $batchId, $revision), $actor);
    }

    private static function checkFile(Check $check, int $version, string $slot, ?string $hash): PrivateFile
    {
        if (PhotoSide::tryFrom($slot) !== null) {
            $photos = CheckImage::query()
                ->where('check_id', $check->id)
                ->where('check_version', $version)
                ->where('side', $slot);
            if ($hash === null) {
                $photos->where('status', '!=', VersionStatus::Superseded->value);
            } else {
                $photos->where('sha256', $hash);
            }
            $photo = $photos->orderByDesc('id')->first() ?? ContractError::Scope->fail();

            return new PrivateFile('image/jpeg', $photo->sha256, $photo->path);
        }

        $evidence = CheckEvidence::ownEvidence($check, $version) ?? ContractError::Scope->fail();
        $file = match ($slot) {
            'signature' => $evidence->signature_path !== null && $evidence->signature_sha256 !== null
                ? new PrivateFile('image/png', $evidence->signature_sha256, $evidence->signature_path)
                : ContractError::Scope->fail(),
            'acknowledgment' => new PrivateFile(
                'application/json; charset=utf-8',
                $evidence->review_digest,
                bytes: $evidence->payload,
            ),
            default => ContractError::Scope->fail(),
        };
        if ($hash !== null && !hash_equals($file->sha256, $hash)) {
            ContractError::Scope->fail();
        }

        return $file;
    }
}
