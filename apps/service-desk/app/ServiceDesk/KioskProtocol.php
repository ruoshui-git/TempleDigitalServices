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

        $currentScreen = static function () use ($request, $station, $screenId, $session): array {
            $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
            $active = self::current($current, $screenId);
            if ($active->generation !== $session->generation) {
                throw new DeskError('E-STALE-SCREEN', DeskState::kiosk($current));
            }

            return [$current, $active];
        };
        $authorize = static function () use ($currentScreen): IdempotencyAccess {
            $currentScreen();

            return IdempotencyAccess::Write;
        };

        $ink = null;
        if ($input->action === 'sign') {
            $ink = SignaturePng::decode($input->signature_png);
            unset($input->signature_png);
            $input->signature_sha256 = hash('sha256', $ink);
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

        $outcome =
            $reservation->outcome
            ?? (
                $ink === null
                    ? Idempotency::mutate($reservation, static function () use (
                        $currentScreen,
                        $input,
                        $screenId,
                    ): IdempotencyOutcome {
                        [$current, $active] = $currentScreen();
                        if ($input->origin === 'manual') {
                            return self::record($active, $current, $screenId, $input);
                        }
                        $registration = GuidedResponse::eligible($current, $active, $input);
                        if ($registration instanceof IdempotencyOutcome) {
                            return $registration;
                        }

                        return GuidedResponse::record(
                            $current,
                            $active,
                            $registration,
                            $input,
                            GuidedResponse::apply($registration, $input),
                        );
                    })
                    : app(SignAgreement::class)->sign($request, $reservation, $currentScreen, $input, $ink)
            );

        return self::responseState(
            $request,
            $station,
            $session->generation,
            $screenId,
            $outcome,
            $reservation->outcome !== null,
        );
    }

    /** @return array<string, mixed> */
    // The replay distinction is required to authorize the correct screen before responding.
    // @mago-expect lint:excessive-parameter-list
    private static function responseState(
        Request $request,
        Workstation $station,
        int $generation,
        string $screenId,
        IdempotencyOutcome $outcome,
        bool $replay,
    ): array {
        $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
        $state = self::snapshot($request->cookie(Devices::COOKIE), $current);
        $resultScreen = !$replay ? $outcome->reference->next_screen_id ?? $screenId : $screenId;
        if (
            $state['generation'] !== $generation
            || !$state['screen'] instanceof stdClass
            || $state['screen']->screen_id !== $resultScreen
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
