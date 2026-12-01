<?php

namespace App\ServiceDesk;

use App\Models\AgreementDocument;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;

final class RegistrationView
{
    /** @return array<string, mixed> */
    public static function summary(Registration $registration): array
    {
        $previous = $registration->previous_registration_id === null
            ? null
            : Registration::query()->find($registration->previous_registration_id);
        $submission = $registration->current_submission_version === null
            ? null
            : DB::table('registration_submissions')
                ->where('registration_id', $registration->id)
                ->where('version', $registration->current_submission_version)
                ->first();
        $document = $registration->current_document_version === null
            ? null
            : AgreementDocument::query()
                ->where('registration_id', $registration->id)
                ->where('version', $registration->current_document_version)
                ->first();

        return [
            'public_id' => $registration->public_id,
            'state' => $registration->state->value,
            'revision' => $registration->revision,
            'paused' => $registration->paused,
            'previous_registration_id' => $previous?->public_id,
            'submission_version' => $registration->current_submission_version,
            'submission' => is_string($submission->data ?? null)
                ? json_decode($submission->data, flags: JSON_THROW_ON_ERROR)
                : null,
            'review_note' => $submission->review_note ?? null,
            'document' => $document === null ? null : self::document($document),
        ];
    }

    /** @return array<string, mixed> */
    private static function document(AgreementDocument $document): array
    {
        $signedAt = DB::table('signatures')->where('document_id', $document->id)->value('signed_at');

        return [
            'document_public_id' => $document->public_id,
            'sha256' => $document->reviewed_sha256,
            'mime' => 'application/pdf',
            'pages' => $document->reviewed_pages,
            'version' => $document->version,
            'submission_version' => $document->submission_version,
            'prepared_at' => $document->prepared_at,
            'status' => $document->status->value,
            'signed_sha256' => $document->signed_sha256,
            'signed_at' => $signedAt,
            'slots' => $signedAt === null
                ? ['reviewed_pdf']
                : ['reviewed_pdf', 'signed_pdf', 'certificate', 'signature'],
        ];
    }
}
