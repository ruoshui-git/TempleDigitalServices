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
use App\Support\Tx;
use Illuminate\Support\Facades\Storage;
use SensitiveParameter;

// Member, staff and report access share exact photo and evidence selection.
// @mago-expect lint:cyclomatic-complexity
final class FileAccess
{
    /** Use at the HTTP response boundary. The checked photo is returned as bytes. */
    public function memberPhoto(
        #[SensitiveParameter]
        string $token,
        string $checkId,
        PhotoSide $side,
        Locale $locale,
    ): PrivateFile {
        [$grantId, $photo] = Tx::read(static function () use ($token, $checkId, $locale, $side): array {
            [$grant, $check, $version] = MemberWorkflow::editing($token, $checkId, $locale);

            return [$grant->id, self::checkPhoto($check, $version->version, $side->value, null)];
        });

        $bytes = Storage::disk('local')->get($photo->path);
        if ($bytes === null || !hash_equals($photo->sha256, hash('sha256', $bytes))) {
            ContractError::Scope->fail();
        }

        // Revalidate in a fresh snapshot once the exact bytes are ready for the response.
        return Tx::read(static function () use (
            $token,
            $checkId,
            $locale,
            $side,
            $grantId,
            $photo,
            $bytes,
        ): PrivateFile {
            [$grant, $check, $version] = MemberWorkflow::editing($token, $checkId, $locale);
            $current = self::checkPhoto($check, $version->version, $side->value, null);
            $selected = [$grantId, $photo->id, $photo->path, $photo->sha256];
            if ([$grant->id, $current->id, $current->path, $current->sha256] !== $selected) {
                ContractError::Scope->fail();
            }

            return new PrivateFile('image/jpeg', $current->sha256, bytes: $bytes);
        });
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
            $permittedHash = self::manifestHashes($row)[$slot] ?? null;
            if ($permittedHash === null || !hash_equals($permittedHash, $hash)) {
                break;
            }

            $check = Check::query()->where('public_id', $checkId)->first() ?? ContractError::Scope->fail();

            return self::checkFile($check, $row['check_version'], $slot, $hash);
        }
        ContractError::Scope->fail();
    }

    /** @return \Generator<int, array{string, 'front'|'back'|'signature'|'acknowledgment', PrivateFile}> */
    public function reportFiles(?User $actor, string $batchId, int $revision): \Generator
    {
        $report = CheckCollectPolicy::report($actor, $batchId, $revision);
        foreach (Manifest::read($report)['rows'] as $row) {
            $id = $row['check_public_id'];
            $check = Check::query()->where('public_id', $id)->first() ?? ContractError::Scope->fail();
            foreach (self::manifestHashes($row) as $slot => $hash) {
                if ($hash === null) {
                    continue;
                }
                yield [$id, $slot, self::checkFile($check, $row['check_version'], $slot, $hash)];
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{front: ?string, back: ?string, signature: ?string, acknowledgment: ?string}
     */
    private static function manifestHashes(array $row): array
    {
        return [
            'front' => $row['images']['front'],
            'back' => $row['images']['back'],
            'signature' => $row['evidence']['signature_sha256'],
            'acknowledgment' => $row['acknowledgment_sha256'],
        ];
    }

    /** @return array<string, mixed> */
    public function secretary(?User $actor, string $batchId, ?int $revision = null): array
    {
        $batch = CheckCollectPolicy::batch($actor, $batchId, secretaryPage: true);
        $actor = CheckCollectPolicy::staff($actor);
        $revision ??= BatchView::effective($batch) ?? ContractError::Scope->fail();

        return BatchView::report($batch, CheckCollectPolicy::report($actor, $batchId, $revision), $actor);
    }

    private static function checkPhoto(Check $check, int $version, string $side, ?string $hash): CheckImage
    {
        $photos = CheckImage::query()
            ->where('check_id', $check->id)
            ->where('check_version', $version)
            ->where('side', $side);
        $eligible = $hash === null
            ? $photos->where('status', '!=', VersionStatus::Superseded->value)
            : $photos->where('sha256', $hash);

        return $eligible->orderByDesc('id')->first() ?? ContractError::Scope->fail();
    }

    private static function checkFile(Check $check, int $version, string $slot, ?string $hash): PrivateFile
    {
        if (PhotoSide::tryFrom($slot) !== null) {
            $photo = self::checkPhoto($check, $version, $slot, $hash);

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
