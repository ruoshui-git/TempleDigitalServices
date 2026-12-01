<?php

namespace App\ServiceDesk;

use App\Enums\RegistrationState as State;
use App\Enums\ScreenType;
use App\Enums\StaffRole;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Support\Tx;
use stdClass;

final class GuidedRegistration
{
    public static function find(User $actor, string $id): Registration
    {
        if (!DeskInput::isId($id)) {
            throw new DeskError('E-SCOPE');
        }
        $registration = Registration::query()->where('public_id', $id)->first() ?? throw new DeskError('E-SCOPE');
        self::session($actor, $registration);

        return $registration;
    }

    public static function session(User $actor, Registration $registration): ServiceSession
    {
        $session = ServiceSession::query()->find($registration->session_id);
        if ($session === null || !DeskState::canRead($actor, $session)) {
            throw new DeskError('E-SCOPE');
        }

        return $session;
    }

    /** @return array<string, mixed> */
    public static function start(User $actor, string $id, stdClass $input): array
    {
        return Tx::write(static function () use ($actor, $id, $input): array {
            $session = Sessions::session($actor, $id);
            $previousId = $input->previous_registration_id;
            if ($previousId !== null && $actor->role !== StaffRole::Admin) {
                throw new DeskError('E-CAPABILITY');
            }
            Sessions::authorizeActive($actor, $session, $input->reason, $input->expected_revision);
            if (SessionRecords::openRegistration($session) !== null) {
                throw new DeskError('E-TRANSITION', DeskState::staff($session));
            }

            $registration = new Registration();
            $registration->session_id = $session->id;
            $registration->state = State::Collecting;
            $registration->revision = 0; // The creation transition writes revision 1.
            $registration->paused = false;
            $registration->created_at = DeskState::now();
            $registration->previous_registration_id = $previousId === null
                ? null
                : self::completedPredecessor($session, $previousId);
            $registration->public_id = $registration->newUniqueId();

            GuidedProgress::finish($actor, $session, $registration, GuidedProgress::info($registration));

            return DeskState::staff($session);
        });
    }

    private static function completedPredecessor(ServiceSession $session, string $id): int
    {
        $previous = Registration::query()->where('session_id', $session->id)->where('public_id', $id)->first();
        if ($previous === null) {
            throw new DeskError('E-SCOPE');
        }
        if ($previous->state !== State::Completed) {
            throw new DeskError('E-TRANSITION', DeskState::staff($session));
        }

        return $previous->id;
    }

    public static function authorize(
        User $actor,
        ServiceSession $session,
        Registration $registration,
        stdClass $input,
    ): void {
        Sessions::authorizeActive($actor, $session, $input->reason, $input->expected_revision);
        if ($registration->revision !== $input->expected_registration_revision) {
            throw new DeskError('E-STALE-REVISION', DeskState::staff($session));
        }
    }

    /** @return array<string, mixed> */
    public static function transition(User $actor, string $id, stdClass $input): array
    {
        return Tx::write(static function () use ($actor, $id, $input): array {
            $registration = self::find($actor, $id);
            $session = self::session($actor, $registration);
            self::authorize($actor, $session, $registration, $input);
            GuidedRegistrationActions::guard($registration, $session, $input->action);

            $screen = match ($input->action) {
                'approve' => GuidedRegistrationActions::approve($registration),
                'request_correction', 'correct_signed' => GuidedRegistrationActions::correction(
                    $registration,
                    $input->note,
                ),
                'add_correction_note' => GuidedRegistrationActions::addCorrectionNote(
                    $registration,
                    $session,
                    $input->note,
                ),
                'present_document' => GuidedRegistrationActions::presentDocument($registration),
                'complete' => GuidedRegistrationActions::complete($registration),
                'cancel' => GuidedRegistrationActions::cancel($registration, $input->cancel_reason),
                default => DeskInput::invalid('action'),
            };
            GuidedProgress::finish($actor, $session, $registration, $screen);

            return DeskState::staff($session);
        });
    }

    /** @return array<string, mixed> */
    public static function resume(User $actor, string $id, stdClass $input): array
    {
        return Tx::write(static function () use ($actor, $id, $input): array {
            $registration = self::find($actor, $id);
            $session = self::session($actor, $registration);
            self::authorize($actor, $session, $registration, $input);
            $stored = $registration->paused_payload;
            if (!$registration->paused || $stored === null) {
                throw new DeskError('E-TRANSITION', DeskState::staff($session));
            }

            $registration->paused = false;
            $registration->paused_payload = null;
            GuidedProgress::finish(
                $actor,
                $session,
                $registration,
                GuidedProgress::screen(ScreenType::from($stored->type), $stored->payload),
            );

            return DeskState::staff($session);
        });
    }
}
