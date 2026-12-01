<?php

namespace App\ServiceDesk;

use App\Enums\ScreenType;
use App\Enums\ServiceSessionStatus;
use App\Models\ServiceSession;
use App\Models\Workstation;
use App\Support\Idempotency;
use App\Support\IdempotencyAccess;
use App\Support\IdempotencyOutcome;
use App\Support\Tx;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

// Snapshot rebuilding and lease authorization share the same exact-screen guards.
// @mago-expect lint:cyclomatic-complexity
final class KioskProtocol
{
    /**
     * Recheck the credential and generation after assembling the state. If a
     * session was replaced during the read, assemble the new generation instead.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(#[\SensitiveParameter] mixed $token, Workstation $station): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $state = DeskState::kiosk($station);
            $current = Devices::resolve($token, $station->id);
            if ($current->session_generation === $station->session_generation) {
                return $state;
            }
            $station = $current;
        }

        throw new DeskError('E-BUSY');
    }

    public static function current(Workstation $station, string $screenId): ServiceSession
    {
        $session = $station->activeSession;
        if (
            $session === null
            || $session->status !== ServiceSessionStatus::Active
            || !DeskInput::isId($screenId)
            || $session->screen->screen_id !== $screenId
        ) {
            throw new DeskError('E-STALE-SCREEN', DeskState::kiosk($station));
        }

        return $session;
    }

    /** @return array{draft_seq: int} */
    public static function draft(Request $request, string $screenId): array
    {
        $station = Devices::fromRequest($request);
        self::current($station, $screenId);
        $input = DeskJson::read($request);
        $draft = ScreenInput::draft($input);

        return Tx::write(static function () use ($request, $screenId, $station, $input, $draft): array {
            $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
            $session = self::current($current, $screenId);
            if (
                $session->screen->type !== ScreenType::InfoRequest->value
                || $session->screen->origin !== $draft->origin
                || $session->response !== null
            ) {
                throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
            }
            if ($session->draft_seq >= $input->seq) {
                throw new DeskError('E-DRAFT-SEQ', DeskState::active($session));
            }

            $session->draft_seq = $input->seq;
            $session->draft = $draft;
            $session->save();

            return ['draft_seq' => $session->draft_seq];
        });
    }

    /** @return array<string, mixed> */
    public static function respond(Request $request, string $screenId): array
    {
        $station = Devices::fromRequest($request);
        $session = self::current($station, $screenId);
        $input = DeskJson::read($request);
        ScreenInput::response($input);

        $authorize = static function () use ($request, $station, $screenId, $session): IdempotencyAccess {
            $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
            $active = self::current($current, $screenId);
            if ($active->generation !== $session->generation) {
                throw new DeskError('E-STALE-SCREEN', DeskState::kiosk($current));
            }

            return IdempotencyAccess::Write;
        };

        // The guided slice owns registration/signature mutations. Reject those
        // inputs before reserving a lease or passing any signature bytes to it.
        if ($input->origin === 'guided') {
            $key = $request->header('Idempotency-Key');
            if ($key === null || preg_match('/\A[A-Za-z0-9_-]{16,64}\z/', $key) !== 1) {
                throw ValidationException::withMessages(['Idempotency-Key' => __('idempotency.invalid_key')]);
            }

            return Tx::write(static function () use ($request, $station, $screenId, $input): never {
                $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
                $active = self::current($current, $screenId);
                GuidedResponse::validate($current, $active, $input);

                throw new DeskError('E-TRANSITION', DeskState::active($active));
            });
        }

        $reservation = Idempotency::reserve(
            [
                'principal_type' => 'kiosk',
                'principal_id' => $station->public_id,
                'action' => 'kiosk.response',
                'resource_public_id' => $screenId,
                'scope_version' => $session->generation,
            ],
            $request->header('Idempotency-Key'),
            $input,
            $authorize,
        );

        $outcome = $reservation->outcome ?? Idempotency::mutate($reservation, static function () use (
            $request,
            $station,
            $input,
            $screenId,
        ): IdempotencyOutcome {
            $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);

            return self::record(self::current($current, $screenId), $current, $screenId, $input);
        });

        $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
        $state = self::snapshot($request->cookie(Devices::COOKIE), $current);
        if (
            $state['generation'] !== $session->generation
            || !$state['screen'] instanceof stdClass
            || $state['screen']->screen_id !== $screenId
        ) {
            throw new DeskError('E-STALE-SCREEN', $state);
        }

        if ($outcome->errorCode !== null) {
            throw new DeskError($outcome->errorCode, $state);
        }
        if ($outcome->resultType !== 'kiosk_response' || ($outcome->reference->screen_id ?? null) !== $screenId) {
            throw new LogicException('Invalid kiosk response reference.');
        }

        return $state;
    }

    private static function record(
        ServiceSession $session,
        Workstation $station,
        string $screenId,
        stdClass $input,
    ): IdempotencyOutcome {
        if ($session->revision !== $input->expected_revision) {
            return IdempotencyOutcome::error('E-STALE-REVISION');
        }
        if (
            $session->screen->type !== $input->type
            || $session->screen->origin !== $input->origin
            || $session->response !== null
        ) {
            return IdempotencyOutcome::error('E-STALE-SCREEN');
        }

        $session->response = $input;
        $session->last_response = (object) ['screen_id' => $screenId, 'value' => $input];
        $session->revision++;
        $session->save();
        SessionEvents::record($session, $station, 'kiosk.response', [
            'screen_id' => $screenId,
            'action' => $input->action,
        ]);

        return IdempotencyOutcome::success(200, 'kiosk_response', (object) ['screen_id' => $screenId]);
    }
}
