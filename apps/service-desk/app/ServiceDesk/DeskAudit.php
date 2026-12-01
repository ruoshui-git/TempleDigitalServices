<?php

namespace App\ServiceDesk;

use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\Support\AuditLogger;

final class DeskAudit
{
    /** @param 'workstation.created'|'workstation.pairing_issued'|'workstation.pairing_revoked'|'workstation.reset' $action */
    public static function workstation(
        User $actor,
        Workstation $station,
        string $action,
        bool $intervention = false,
    ): void {
        self::record(
            strtoupper($actor->public_id),
            $station,
            $action,
            [
                'generation' => $station->session_generation,
            ],
            $intervention ? 'admin_intervention' : null,
        );
    }

    public static function presentation(User $actor, ServiceSession $session): void
    {
        self::record(
            strtoupper($actor->public_id),
            $session,
            'screen.presented',
            [
                'generation' => $session->generation,
                'revision' => $session->revision,
            ],
            $actor->id !== $session->employee_id ? 'admin_intervention' : null,
        );
    }

    public static function externalCompletion(User $actor, ServiceSession $session, ?string $reasonCode): void
    {
        self::record(
            strtoupper($actor->public_id),
            $session,
            'external.completed',
            ['revision' => $session->revision, 'generation' => $session->generation],
            $reasonCode,
        );
    }

    /** @param 'workstation.paired'|'workstation.credential_rotated' $action */
    public static function pairing(Workstation $station, string $action): void
    {
        self::record(
            $station->public_id,
            $station,
            $action,
            ['generation' => $station->session_generation],
            null,
            actorType: 'kiosk',
        );
    }

    /** @param array<string, int> $changes */
    // Keep the allowlisted fields distinct from the actor and subject identifiers.
    // @mago-expect lint:excessive-parameter-list
    private static function record(
        string $actorId,
        Workstation|ServiceSession $subject,
        string $action,
        array $changes,
        ?string $reasonCode,
        string $actorType = 'staff',
    ): void {
        AuditLogger::record(
            [
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'subject_type' => $subject instanceof Workstation ? 'workstation' : 'session',
                'subject_public_id' => $subject->public_id,
                'action' => $action,
            ],
            $changes,
            $reasonCode,
        );
    }
}
