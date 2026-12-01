<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\Enums\PhotoSide;
use App\Enums\VersionStatus;
use App\Models\Check;
use App\Models\CheckImage;
use App\Models\CheckVersion;
use App\Models\User;
use App\Support\CanonicalJson;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

// The related contract guards are kept together so their ordering is visible.
// @mago-expect lint:too-many-methods
final class CheckVersions
{
    public static function version(Check $check, ?int $number = null): CheckVersion
    {
        return CheckVersion::query()
            ->where('check_id', $check->id)
            ->where('version', $number ?? $check->current_version)
            ->firstOrFail();
    }

    public static function pending(Check $check): ?CheckVersion
    {
        return CheckVersion::query()
            ->where('check_id', $check->id)
            ->where('status', VersionStatus::Pending->value)
            ->first();
    }

    /** @return array<string, int|string|null> */
    public static function values(CheckVersion $version): array
    {
        return json_decode($version->data, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function stage(Check $check, User|string $actor): CheckVersion
    {
        $pending = self::pending($check);
        if ($pending !== null) {
            return $pending;
        }

        $current = self::version($check);
        $number = (int) DB::table('check_versions')->where('check_id', $check->id)->max('version') + 1;
        self::insertVersion($check->id, $number, VersionStatus::Pending, self::values($current), $actor);
        foreach (self::livePhotos($check, $current->version) as $image) {
            $metadata = $image->getAttributes();
            unset($metadata['id']);
            DB::table('check_images')->insert([
                ...$metadata,
                'check_version' => $number,
                'status' => VersionStatus::Pending->value,
            ]);
        }

        return self::version($check, $number);
    }

    /** @param array<string, int|string|null> $values */
    public static function insertVersion(
        int $checkId,
        int $version,
        VersionStatus $status,
        array $values,
        User|string $actor,
    ): void {
        DB::table('check_versions')->insert([
            'check_id' => $checkId,
            'version' => $version,
            'status' => $status->value,
            'data' => CanonicalJson::encode($values),
            'created_by_type' => $actor instanceof User ? 'staff' : 'member',
            'created_by_id' => $actor instanceof User ? strtoupper($actor->public_id) : $actor,
            'created_at' => Input::now(),
        ]);
    }

    /**
     * @param array<string, int|string|null> $changes
     * @return array<string, int|string|null>
     */
    public static function editVersion(CheckVersion $version, array $changes): array
    {
        if ($version->status === VersionStatus::Superseded) {
            ContractError::Transition->fail();
        }
        $values = [...self::values($version), ...$changes];
        DB::table('check_versions')
            ->where('check_id', $version->check_id)
            ->where('version', $version->version)
            ->update(['data' => CanonicalJson::encode($values)]);

        return $values;
    }

    /** @return Collection<int, CheckImage> */
    public static function livePhotos(Check $check, int $number): Collection
    {
        return CheckImage::query()
            ->where('check_id', $check->id)
            ->where('check_version', $number)
            ->where('status', '!=', VersionStatus::Superseded->value)
            ->orderByDesc('side')
            ->get();
    }

    /** @return array{front: ?string, back: ?string} */
    public static function hashes(Check $check, int $number): array
    {
        $hashes = ['front' => null, 'back' => null];
        foreach (self::livePhotos($check, $number) as $photo) {
            $hashes[$photo->side->value] = $photo->sha256;
        }

        return $hashes;
    }

    public static function checkPhotos(Check $check, int $number): void
    {
        $hashes = self::hashes($check, $number);
        if ($check->front_required && $hashes['front'] === null || $check->back_required && $hashes['back'] === null) {
            ContractError::AttachmentRequired->fail();
        }
    }

    /** @param array{path: string, sha256: string, width: int, height: int, bytes: int} $photo */
    public static function replacePhoto(CheckVersion $version, PhotoSide $side, array $photo, User|string $actor): void
    {
        $slots = DB::table('check_images')
            ->where('check_id', $version->check_id)
            ->where('check_version', $version->version)
            ->where('side', $side->value);
        if ((clone $slots)->where('uploaded_in_version', $version->version)->count() >= 6) {
            ContractError::ImageLimit->fail();
        }
        (clone $slots)
            ->where('status', '!=', VersionStatus::Superseded->value)
            ->update(['status' => VersionStatus::Superseded->value]);
        $slots->insert([
            'check_id' => $version->check_id,
            'check_version' => $version->version,
            'uploaded_in_version' => $version->version,
            'side' => $side->value,
            'mime' => 'image/jpeg',
            'status' => $version->status->value,
            'uploaded_by_type' => $actor instanceof User ? 'staff' : 'member',
            'uploaded_by_id' => $actor instanceof User ? strtoupper($actor->public_id) : $actor,
            'created_at' => Input::now(),
            ...$photo,
        ]);
    }

    public static function supersede(CheckVersion $version, string $reason): void
    {
        DB::table('check_versions')
            ->where('check_id', $version->check_id)
            ->where('version', $version->version)
            ->update(['status' => VersionStatus::Superseded->value]);
        DB::table('check_images')
            ->where('check_id', $version->check_id)
            ->where('check_version', $version->version)
            ->where('status', '!=', VersionStatus::Superseded->value)
            ->update(['status' => VersionStatus::Superseded->value]);
        DB::table('evidence')
            ->where('check_id', $version->check_id)
            ->where('version', $version->version)
            ->whereNull('superseded_at')
            ->update(['superseded_at' => Input::now(), 'superseded_reason' => $reason]);
    }

    public static function activate(CheckVersion $version): void
    {
        DB::table('check_versions')
            ->where('check_id', $version->check_id)
            ->where('version', $version->version)
            ->update(['status' => VersionStatus::Current->value]);
        DB::table('check_images')
            ->where('check_id', $version->check_id)
            ->where('check_version', $version->version)
            ->where('status', VersionStatus::Pending->value)
            ->update(['status' => VersionStatus::Current->value]);
    }
}
