<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Enums\ServiceSessionStatus;
use App\Models\AgreementDocument;
use App\Models\ManualAsset;
use App\Models\Registration;
use App\Models\Workstation;
use stdClass;

// Grant resolution checks active scope, the exact screen reference and the stored artifact.
// @mago-expect lint:cyclomatic-complexity
final class KioskDocumentGrant
{
    /** @return array{path: string, sha256: string, mime: string, screen_id: string} */
    public static function resolve(Workstation $station, int $generation, string $id, string $slot): array
    {
        $session = $station->activeSession;
        if (
            $session === null
            || $session->status !== ServiceSessionStatus::Active
            || $session->generation !== $generation
        ) {
            throw new DeskError('E-SCOPE');
        }
        $screen = $session->screen;
        if (!in_array($screen->type, [ScreenType::Document->value, ScreenType::Signature->value], true)) {
            throw new DeskError('E-SCOPE');
        }

        $payload = $screen->payload;
        $reference = $payload->document ?? null;
        if (
            ($payload->documents ?? null) !== [$id]
            || !$reference instanceof stdClass
            || ($reference->document_public_id ?? null) !== $id
            || !is_string($reference->sha256 ?? null)
        ) {
            throw new DeskError('E-SCOPE');
        }

        $asset = match ([$screen->origin, $screen->type]) {
            ['manual', 'document'] => self::manual($id, $slot, $reference),
            ['guided', 'document'] => self::guided(
                $id,
                $slot,
                $reference,
                $session->id,
                RegistrationState::DocumentReview,
            ),
            ['guided', 'signature'] => self::guided(
                $id,
                $slot,
                $reference,
                $session->id,
                RegistrationState::AwaitingSignature,
            ),
            default => throw new DeskError('E-SCOPE'),
        };

        return [...$asset, 'screen_id' => $screen->screen_id];
    }

    /** @return array{path: string, sha256: string, mime: string} */
    private static function manual(string $id, string $slot, stdClass $reference): array
    {
        $asset = ManualAsset::query()->where('public_id', $id)->first();
        if (
            $asset === null
            || $slot !== ($asset->mime === 'application/pdf' ? 'reviewed_pdf' : 'image')
            || $asset->mime !== ($reference->mime ?? null)
            || !hash_equals($asset->sha256, $reference->sha256)
        ) {
            throw new DeskError('E-SCOPE');
        }

        return ['path' => $asset->path, 'sha256' => $asset->sha256, 'mime' => $asset->mime];
    }

    /** @return array{path: string, sha256: string, mime: string} */
    private static function guided(
        string $id,
        string $slot,
        stdClass $reference,
        int $sessionId,
        RegistrationState $requiredState,
    ): array {
        if ($slot !== 'reviewed_pdf' || ($reference->mime ?? null) !== 'application/pdf') {
            throw new DeskError('E-SCOPE');
        }

        $document = AgreementDocument::query()->where('public_id', $id)->first();
        $registration = $document === null ? null : Registration::query()->find($document->registration_id);
        if (
            $document === null
            || $registration === null
            || $registration->session_id !== $sessionId
            || $registration->state !== $requiredState
            || $registration->paused
            || $registration->current_document_version !== $document->version
            || $document->status !== AgreementStatus::Prepared
            || !hash_equals($document->reviewed_sha256, $reference->sha256)
        ) {
            throw new DeskError('E-SCOPE');
        }

        return [
            'path' => $document->reviewed_pdf_path,
            'sha256' => $document->reviewed_sha256,
            'mime' => 'application/pdf',
        ];
    }
}
