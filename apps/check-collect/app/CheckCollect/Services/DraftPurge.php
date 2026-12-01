<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\Data\Input;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class DraftPurge
{
    public static function run(): void
    {
        Tx::write(self::purgeLocked(...), self::clean(...));
    }

    /** @param list<string> $paths */
    public static function clean(array $paths): void
    {
        PrivateAssets::deleteUnreferenced($paths);
        $disk = Storage::disk('local');
        PrivateAssets::deleteUnreferenced([
            ...$disk->allFiles('images'),
            ...$disk->allFiles('signatures'),
            ...$disk->allFiles('pdf'),
        ], orphanScan: true);
    }

    /**
     * The caller holds the write lock. Return private path candidates for after commit.
     *
     * @return list<string>
     */
    public static function purgeLocked(): array
    {
        $paths = [];
        $drafts = DB::table('checks')
            ->where('status', 'draft')
            ->whereNotExists(static function ($query): void {
                $query
                    ->from('member_grants')
                    ->whereColumn('check_id', 'checks.id')
                    ->where('kind', 'draft')
                    ->where('credential', 'cookie')
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', Input::now());
            })
            ->get(['id', 'public_id']);
        foreach ($drafts as $draft) {
            $images = DB::table('check_images')->where('check_id', $draft->id);
            $evidence = DB::table('evidence')->where('check_id', $draft->id);
            $paths = [
                ...$paths,
                ...$images->pluck('path'),
                ...$evidence->whereNotNull('signature_path')->pluck('signature_path'),
            ];
            DB::table('checks')
                ->where('id', $draft->id)
                ->update(['current_evidence_id' => null, 'current_version' => null]);
            DB::table('idempotency_keys')->where('resource_public_id', $draft->public_id)->delete();
            DB::table('member_grants')->where('check_id', $draft->id)->delete();
            $images->delete();
            DB::table('evidence')->where('check_id', $draft->id)->delete();
            DB::table('check_versions')->where('check_id', $draft->id)->delete();
            DB::table('checks')->where('id', $draft->id)->delete();
        }

        return $paths;
    }
}
