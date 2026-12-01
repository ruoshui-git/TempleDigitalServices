<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Enums\ServiceSessionStatus;
use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\Support\AuditLogger;
use stdClass;

final class SessionRecords
{
    public static function open(User $actor, Workstation $station, ?string $publicId = null): ServiceSession
    {
        $session = new ServiceSession();
        if ($publicId !== null) {
            $session->public_id = $publicId;
        }
        $session->employee_id = $actor->id;
        $session->workstation_id = $station->id;
        $session->generation = $station->session_generation + 1;
        $session->revision = 1;
        $session->status = ServiceSessionStatus::Active;
        $session->screen = Presentations::manual(ScreenType::Welcome, new stdClass());
        $session->started_at = DeskState::now();
        $session->save();
        // SQLite supplies defaults for newly inserted rows.
        $session->refresh();

        self::advance($station, $session);
        SessionEvents::record($session, $actor, 'session.started', [
            'generation' => $session->generation,
            'reason_code' => null,
        ]);
        self::audit($actor, $session, 'session.start');

        return $session;
    }

    public static function advance(Workstation $station, ?ServiceSession $next): void
    {
        $station->active_session_id = $next?->id;
        $station->session_generation++;
        $station->generation_changed_at = DeskState::now();
        $station->save();
        $station->setRelation('activeSession', $next);
    }

    public static function close(
        User $actor,
        ServiceSession $session,
        ?string $reason,
        ?string $reasonCode,
        string $action = 'session.end',
    ): void {
        $registration = self::openRegistration($session);
        if ($registration !== null) {
            self::cancelRegistration($registration);
            $registration->revision++;
            $registration->save();
            self::registrationEvent($actor, $session, $registration);
        }

        $session->status = ServiceSessionStatus::Ended;
        $session->end_reason = match ($action) {
            'workstation.reset' => 'reset',
            'session.takeover' => 'takeover',
            default => 'ended',
        };
        $session->ended_at = DeskState::now();
        $session->revision++;
        $session->save();

        SessionEvents::record($session, $actor, 'session.ended', [
            'generation' => $session->generation,
            'reason_code' => $reasonCode,
            ...($action === 'session.end' && $reason !== null ? ['reason' => $reason] : []),
        ]);
        if ($action !== 'session.end') {
            SessionEvents::record($session, $actor, $action, [
                'generation' => $session->generation + (int) ($action === 'workstation.reset'),
                'reason_code' => $reasonCode,
                'reason' => $reason,
            ]);
        }
        self::audit($actor, $session, $action === 'workstation.reset' ? 'session.end' : $action, $reasonCode);
    }

    public static function cancelRegistration(Registration $registration): void
    {
        AgreementDocument::query()
            ->where('registration_id', $registration->id)
            ->where('status', AgreementStatus::Prepared->value)
            ->update(['status' => AgreementStatus::Superseded->value]);
        $registration->state = RegistrationState::Cancelled;
        $registration->ended_at = DeskState::now();
        $registration->paused = false;
        $registration->paused_payload = null;
    }

    public static function openRegistration(ServiceSession $session): ?Registration
    {
        return Registration::query()
            ->where('session_id', $session->id)
            ->whereNotIn('state', [RegistrationState::Completed->value, RegistrationState::Cancelled->value])
            ->first();
    }

    public static function registrationEvent(
        User|Workstation $actor,
        ServiceSession $session,
        Registration $registration,
    ): void {
        SessionEvents::record($session, $actor, 'registration.transition', [
            'registration_public_id' => $registration->public_id,
            'state' => $registration->state->value,
            'revision' => $registration->revision,
            'paused' => $registration->paused,
        ]);
    }

    private static function audit(User $actor, ServiceSession $session, string $action, ?string $reason = null): void
    {
        AuditLogger::record(
            [
                'actor_type' => 'staff',
                'actor_id' => strtoupper($actor->public_id),
                'action' => $action,
                'subject_type' => 'session',
                'subject_public_id' => $session->public_id,
            ],
            [
                'revision' => $session->revision,
                'generation' => $session->generation,
                'status' => $session->status->value,
            ],
            $reason,
        );
    }

    /** @return array<string, mixed> */
    public static function summary(ServiceSession $session): array
    {
        return [
            'public_id' => $session->public_id,
            'workstation_public_id' => $session->workstation->public_id,
            'employee_public_id' => strtoupper($session->employee->public_id),
            'generation' => $session->generation,
            'status' => $session->status->value,
            'revision' => $session->revision,
            'started_at' => $session->started_at,
            'ended_at' => $session->ended_at,
            'end_reason' => $session->end_reason,
        ];
    }
}
