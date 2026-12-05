<?php

namespace App\ServiceDesk;

use App\Enums\ScreenType;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\Support\Tx;
use Illuminate\Http\Request;
use stdClass;

// Launch, return and completion share the kiosk revision and screen checks.
// @mago-expect lint:cyclomatic-complexity
final class ExternalWorkflow
{
    /** @return array<string, mixed> */
    public static function kiosk(Request $request, string $screenId, bool $launch): array
    {
        $station = Devices::fromRequest($request);
        self::current($station, $screenId);
        $input = DeskInput::object(DeskJson::read($request), ['expected_revision']);
        $revision = SessionInput::revision($input);

        $result = Tx::write(static function () use ($request, $station, $screenId, $revision, $launch): array {
            $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
            $session = self::current($current, $screenId);
            if ($session->revision !== $revision) {
                throw new DeskError('E-STALE-REVISION', DeskState::active($session));
            }

            return $launch ? self::launch($current, $session) : self::requestReturn($current, $session);
        });

        $current = Devices::resolve($request->cookie(Devices::COOKIE), $station->id);
        self::current($current, $screenId);

        return $result;
    }

    private static function current(Workstation $station, string $screenId): ServiceSession
    {
        $session = KioskProtocol::current($station, $screenId);
        if ($session->screen->type !== ScreenType::ExternalApp->value) {
            throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
        }

        return $session;
    }

    /** @return array<string, mixed> */
    private static function launch(Workstation $station, ServiceSession $session): array
    {
        $screen = $session->screen;
        if ($screen->payload->app_key === ExternalPresentation::RETIRED_KEY) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
        if (($screen->launch_consumed_at ?? null) !== null) {
            return ['result' => 'return_pending', 'state' => DeskState::active($session)];
        }

        if ($screen->payload->mode !== 'iframe') {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }
        $app = ExternalPresentation::active($screen->payload->app_key);
        $url = ExternalPresentation::destination($app);
        if (ExternalPresentation::viewOnly($app) !== (($screen->payload->banner ?? null) !== null)) {
            throw new DeskError('E-EXTERNAL-BLOCKED');
        }

        $screen->launch_consumed_at = DeskState::now();
        self::record($station, $session, $screen, 'external.launched');

        return ['result' => 'launch', 'url' => $url, 'mode' => 'iframe', 'state' => DeskState::active($session)];
    }

    /** @return array<string, mixed> */
    private static function requestReturn(Workstation $station, ServiceSession $session): array
    {
        $screen = $session->screen;
        if (($screen->return_requested_at ?? null) === null) {
            $screen->return_requested_at = DeskState::now();
            self::record($station, $session, $screen, 'external.return_requested');
        }

        return DeskState::active($session);
    }

    /** @return array<string, mixed> */
    public static function complete(User $actor, string $id, stdClass $input): array
    {
        $screenId = DeskInput::id($input->screen_id, 'screen_id');
        $revision = SessionInput::revision($input);
        $reason = SessionInput::reason($input);

        return Tx::write(static function () use ($actor, $id, $screenId, $revision, $reason): array {
            $session = Sessions::session($actor, $id);
            $intervention = Sessions::authorizeActive($actor, $session, $reason, $revision);
            $screen = $session->screen;
            if (
                $screen->screen_id !== $screenId
                || $screen->type !== ScreenType::ExternalApp->value
                || $screen->payload->app_key !== ExternalPresentation::MOCK_KEY
                || ($screen->payload->banner ?? null) !== null
                || ($screen->launch_consumed_at ?? null) === null
            ) {
                throw new DeskError('E-TRANSITION', DeskState::staff($session));
            }
            if (($screen->external_completed_at ?? null) === null) {
                $screen->external_completed_at = DeskState::now();
                self::record($actor, $session, $screen, 'external.completed');
                DeskAudit::externalCompletion($actor, $session, $intervention);
            }

            return DeskState::staff($session);
        });
    }

    private static function record(
        User|Workstation $actor,
        ServiceSession $session,
        stdClass $screen,
        string $type,
    ): void {
        $session->screen = $screen;
        $session->revision++;
        $session->save();
        SessionEvents::record($session, $actor, $type, [
            'screen_id' => $screen->screen_id,
            'app_key' => $screen->payload->app_key,
        ]);
    }
}
