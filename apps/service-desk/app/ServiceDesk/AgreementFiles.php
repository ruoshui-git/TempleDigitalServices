<?php

namespace App\ServiceDesk;

use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AgreementFiles
{
    /** @return list<array<string, mixed>> */
    public static function forRegistration(Registration $registration): array
    {
        return AgreementDocument::query()
            ->where('registration_id', $registration->id)
            ->orderByDesc('version')
            ->get()
            ->map(RegistrationView::document(...))
            ->values()
            ->all();
    }

    public static function serve(Request $request, User $actor, string $id, string $slot): Response
    {
        $grant = self::grant($actor, $id, $slot);
        $extension = match ($slot) {
            'certificate' => 'json',
            'signature' => 'png',
            default => 'pdf',
        };

        return PrivateFileResponse::serve(
            $request,
            $id,
            $grant,
            static function () use ($actor, $id, $slot, $grant): void {
                if (self::grant($actor, $id, $slot) !== $grant) {
                    throw new DeskError('E-SCOPE');
                }
            },
            'agreement-' . $id . '-' . $slot . '.' . $extension,
        );
    }

    /** @return array{path: string, sha256: string, mime: string} */
    private static function grant(User $actor, string $id, string $slot): array
    {
        if (!DeskInput::isId($id)) {
            throw new DeskError('E-SCOPE');
        }
        $document = AgreementDocument::query()->where('public_id', $id)->first() ?? throw new DeskError('E-SCOPE');
        $registration = Registration::query()->findOrFail($document->registration_id);
        GuidedRegistration::session($actor, $registration);
        if ($slot === 'reviewed_pdf') {
            return [
                'path' => $document->reviewed_pdf_path,
                'sha256' => $document->reviewed_sha256,
                'mime' => 'application/pdf',
            ];
        }
        if (
            $document->signed_pdf_path === null
            || $document->signed_sha256 === null
            || $document->certificate === null
        ) {
            throw new DeskError('E-SCOPE');
        }

        return match ($slot) {
            'signed_pdf' => [
                'path' => $document->signed_pdf_path,
                'sha256' => $document->signed_sha256,
                'mime' => 'application/pdf',
            ],
            'certificate' => [
                'path' => dirname($document->signed_pdf_path) . '/certificate.json',
                'sha256' => hash('sha256', $document->certificate),
                'mime' => 'application/json',
            ],
            'signature' => self::signature($document),
            default => throw new DeskError('E-SCOPE'),
        };
    }

    /** @return array{path: string, sha256: string, mime: string} */
    private static function signature(AgreementDocument $document): array
    {
        $signature = DB::table('signatures')
            ->where('document_id', $document->id)
            ->first(['image_path', 'image_sha256']);
        if (!is_string($signature->image_path ?? null) || !is_string($signature->image_sha256 ?? null)) {
            throw new DeskError('E-SCOPE');
        }

        return ['path' => $signature->image_path, 'sha256' => $signature->image_sha256, 'mime' => 'image/png'];
    }
}
