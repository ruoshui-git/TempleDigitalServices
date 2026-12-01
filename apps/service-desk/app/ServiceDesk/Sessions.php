<?php

namespace App\ServiceDesk;

use App\Enums\ServiceSessionStatus;
use App\Enums\StaffRole;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\Support\Tx;

// Session lifecycle guards share the same station, revision and intervention policy.
// @mago-expect lint:cyclomatic-complexity
final class Sessions
{
    public static function station(string $id): Workstation
    {
        if (!DeskInput::isId($id)) {
            throw new DeskError('E-SCOPE');
        }

        return Workstation::query()->where('public_id', $id)->first() ?? throw new DeskError('E-SCOPE');
    }

    public static function session(User $actor, string $id): ServiceSession
    {
        if (!DeskInput::isId($id)) {
            throw new DeskError('E-SCOPE');
        }
        $session = ServiceSession::query()->where('public_id', $id)->first();
        if ($session === null || !DeskState::canRead($actor, $session)) {
            throw new DeskError('E-SCOPE');
        }

        return $session;
    }

    /** @return array<string, mixed> */
    public static function start(User $actor, string $id, int $generation): array
    {
        return Tx::write(static function () use ($actor, $id, $generation): array {
            $station = self::station($id);
            if ($station->activeSession !== null && !DeskState::canRead($actor, $station->activeSession)) {
                throw new DeskError('E-TRANSITION', DeskState::conflict($station, $actor));
            }
            self::expectStation($actor, $station, $generation);
            if ($station->activeSession !== null) {
                throw new DeskError('E-TRANSITION', DeskState::conflict($station, $actor));
            }

            return DeskState::staff(SessionRecords::open($actor, $station));
        });
    }

    /** @return array<string, mixed> */
    public static function end(User $actor, string $id, int $revision, ?string $reason): array
    {
        return Tx::write(static function () use ($actor, $id, $revision, $reason): array {
            $session = self::session($actor, $id);
            $station = $session->workstation;
            $intervention = self::authorizeActive($actor, $session, $reason, $revision);
            SessionRecords::close($actor, $session, $reason ?? 'ended', $intervention);
            SessionRecords::advance($station, null);

            return DeskState::result($station, $actor);
        });
    }

    /** @return array<string, mixed> */
    public static function reset(User $actor, string $id, int $generation, ?int $revision, ?string $reason): array
    {
        return Tx::write(static function () use ($actor, $id, $generation, $revision, $reason): array {
            $station = self::station($id);
            $session = $station->activeSession;
            $intervention = $session === null ? null : self::intervention($actor, $session, $reason);
            self::expectStation($actor, $station, $generation, $revision, checkRevision: true);
            if ($session !== null) {
                SessionRecords::close($actor, $session, $reason ?? 'reset', $intervention);
                SessionEvents::record($session, $actor, 'workstation.reset', [
                    'generation' => $station->session_generation + 1,
                    'reason_code' => $intervention,
                ]);
            }
            SessionRecords::advance($station, null);
            DeskAudit::workstation($actor, $station, 'workstation.reset', $intervention !== null);

            return DeskState::result($station, $actor);
        });
    }

    /** @return array<string, mixed> */
    public static function takeover(User $actor, string $id, int $generation, int $revision, string $reason): array
    {
        return Tx::write(static function () use ($actor, $id, $generation, $revision, $reason): array {
            $station = self::station($id);
            $session = $station->activeSession;
            self::expectStation($actor, $station, $generation, $revision, checkRevision: $session !== null);
            if ($session === null) {
                throw new DeskError('E-TRANSITION', DeskState::conflict($station, $actor));
            }

            SessionRecords::close($actor, $session, $reason, 'admin_intervention', 'session.takeover');
            $next = SessionRecords::open($actor, $station);

            return DeskState::staff($next);
        });
    }

    public static function authorizeActive(
        User $actor,
        ServiceSession $session,
        ?string $reason,
        int $revision,
    ): ?string {
        if (
            $session->status !== ServiceSessionStatus::Active
            || $session->workstation->active_session_id !== $session->id
        ) {
            throw new DeskError('E-TRANSITION', DeskState::staff($session));
        }

        $intervention = self::intervention($actor, $session, $reason);
        if ($session->revision !== $revision) {
            throw new DeskError('E-STALE-REVISION', DeskState::staff($session));
        }

        return $intervention;
    }

    private static function intervention(User $actor, ServiceSession $session, ?string $reason): ?string
    {
        if ($actor->id === $session->employee_id) {
            return null;
        }
        if ($actor->role !== StaffRole::Admin) {
            throw new DeskError('E-CAPABILITY');
        }
        if ($reason === null) {
            DeskInput::invalid('reason');
        }

        return 'admin_intervention';
    }

    private static function expectStation(
        User $actor,
        Workstation $station,
        int $generation,
        ?int $revision = null,
        bool $checkRevision = false,
    ): void {
        if (
            $station->session_generation !== $generation
            || $checkRevision && $station->activeSession?->revision !== $revision
        ) {
            throw new DeskError('E-STALE-REVISION', DeskState::conflict($station, $actor));
        }
    }
}
