<?php

namespace App\ServiceDesk;

use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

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
            $actor,
            $station,
            $action,
            [
                'generation' => $station->session_generation,
            ],
            $intervention,
        );
    }

    public static function presentation(User $actor, ServiceSession $session): void
    {
        self::record(
            $actor,
            $session,
            'screen.presented',
            [
                'generation' => $session->generation,
                'revision' => $session->revision,
            ],
            $actor->id !== $session->employee_id,
        );
    }

    /** @param array<string, int> $changes */
    private static function record(
        User $actor,
        Workstation|ServiceSession $subject,
        string $action,
        array $changes,
        bool $intervention,
    ): void {
        // Service Desk-specific actions use the existing append-only audit table.
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit writes require the mutation transaction.');
        }

        DB::table('audit_events')->insert([
            'actor_type' => 'staff',
            'actor_id' => strtoupper($actor->public_id),
            'subject_type' => $subject instanceof Workstation ? 'workstation' : 'session',
            'subject_public_id' => $subject->public_id,
            'action' => $action,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'reason' => $intervention ? 'admin_intervention' : null,
            'request_id' => (string) Str::ulid(),
            'created_at' => DeskState::now(),
        ]);
    }
}
