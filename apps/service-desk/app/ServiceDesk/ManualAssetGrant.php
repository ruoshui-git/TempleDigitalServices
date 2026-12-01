<?php

namespace App\ServiceDesk;

use App\Models\ManualAsset;
use stdClass;

final class ManualAssetGrant
{
    /** @return array{path: string, sha256: string, mime: string, document_public_id: string} */
    public static function resolve(stdClass $screen, string $slot): array
    {
        $reference = $screen->payload->document ?? null;
        $id = $reference->document_public_id ?? null;
        if (
            $screen->origin !== 'manual'
            || $screen->type !== 'document'
            || !is_string($id)
            || ($screen->payload->documents ?? null) !== [$id]
            || !is_string($reference->sha256 ?? null)
        ) {
            throw new DeskError('E-SCOPE');
        }
        $asset = ManualAsset::query()->where('public_id', $id)->first();
        if (
            $asset === null
            || $slot !== ($asset->mime === 'application/pdf' ? 'reviewed_pdf' : 'image')
            || $asset->mime !== ($reference->mime ?? null)
            || !hash_equals($asset->sha256, $reference->sha256)
        ) {
            throw new DeskError('E-SCOPE');
        }

        return [
            'path' => $asset->path,
            'sha256' => $asset->sha256,
            'mime' => $asset->mime,
            'document_public_id' => $id,
        ];
    }
}
