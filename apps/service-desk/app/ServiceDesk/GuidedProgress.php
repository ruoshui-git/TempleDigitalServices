<?php

namespace App\ServiceDesk;

use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\Support\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

final class GuidedProgress
{
    public static function submission(Registration $registration): Builder
    {
        return DB::table('registration_submissions')
            ->where('registration_id', $registration->id)
            ->where('version', $registration->current_submission_version);
    }

    public static function values(Registration $registration): stdClass
    {
        $data = self::submission($registration)->value('data');
        if (!is_string($data)) {
            throw new LogicException('Guided registration has no current submission.');
        }

        return json_decode($data, flags: JSON_THROW_ON_ERROR);
    }

    public static function document(Registration $registration): AgreementDocument
    {
        return (
            AgreementDocument::query()
                ->where('registration_id', $registration->id)
                ->where('version', $registration->current_document_version)
                ->first() ?? throw new LogicException('Guided registration has no current document.')
        );
    }

    public static function info(Registration $registration, ?stdClass $prefill = null, ?string $note = null): stdClass
    {
        return self::screen(ScreenType::InfoRequest, (object) [
            'registration_public_id' => $registration->public_id,
            'prefill' => $prefill ?? (object) [
                'name' => null,
                'phone' => null,
                'email' => null,
                'address' => null,
                'preferred_language' => null,
                'emergency_contact' => null,
                'consent_registration' => null,
                'consent_contact' => null,
            ],
            'correction_note' => $note,
        ]);
    }

    public static function message(ScreenType $type, string $message): stdClass
    {
        return self::screen($type, (object) ['message_key' => 'sd.registration.' . $message]);
    }

    public static function grant(AgreementDocument $document): stdClass
    {
        return (object) [
            'document' => (object) [
                'document_public_id' => $document->public_id,
                'sha256' => $document->reviewed_sha256,
                'mime' => 'application/pdf',
                'pages' => $document->reviewed_pages,
            ],
            'documents' => [$document->public_id],
        ];
    }

    public static function screen(ScreenType $type, stdClass $payload): stdClass
    {
        $screen = Presentations::manual($type, $payload);
        $screen->origin = 'guided';

        return $screen;
    }

    public static function finish(
        User|Workstation $actor,
        ServiceSession $session,
        Registration $registration,
        stdClass $screen,
    ): void {
        $registration->revision++;
        $registration->save();

        $session->screen = $screen;
        $session->draft = null;
        $session->draft_seq = 0;
        $session->response = null;
        $session->revision++;
        $session->save();

        SessionRecords::registrationEvent($actor, $session, $registration);
        SessionEvents::record($session, $actor, 'screen.presented', [
            'screen_id' => $screen->screen_id,
            'type' => $screen->type,
            'origin' => $screen->origin,
        ]);
        self::audit($actor, $session, $registration);
    }

    private static function audit(User|Workstation $actor, ServiceSession $session, Registration $registration): void
    {
        $staff = $actor instanceof User;
        $reason = match (true) {
            $staff && $actor->id !== $session->employee_id => 'admin_intervention',
            $registration->state === RegistrationState::Cancelled => 'registration_cancelled',
            default => null,
        };

        AuditLogger::record(
            [
                'actor_type' => $staff ? 'staff' : 'kiosk',
                'actor_id' => strtoupper($actor->public_id),
                'action' => 'registration.transition',
                'subject_type' => 'registration',
                'subject_public_id' => $registration->public_id,
            ],
            [
                'state' => $registration->state->value,
                'revision' => $registration->revision,
                'paused' => $registration->paused,
            ],
            $reason,
        );
    }
}
