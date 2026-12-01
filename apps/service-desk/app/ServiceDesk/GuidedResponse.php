<?php

namespace App\ServiceDesk;

use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\Workstation;
use App\Support\IdempotencyOutcome;
use Illuminate\Support\Facades\DB;
use stdClass;

// @mago-expect lint:cyclomatic-complexity
final class GuidedResponse
{
    private static function validate(Workstation $station, ServiceSession $session, stdClass $input): Registration
    {
        if ($session->revision !== $input->expected_revision) {
            throw new DeskError('E-STALE-REVISION', DeskState::active($session));
        }
        $screen = $session->screen;
        $registration = SessionRecords::openRegistration($session);
        $allowedStates = match ($input->action) {
            'submit_registration' => [RegistrationState::Collecting, RegistrationState::CorrectionRequested],
            'confirm', 'request_correction' => [RegistrationState::AwaitingConfirmation],
            'acknowledge_review' => [RegistrationState::DocumentReview],
            'sign' => [RegistrationState::AwaitingSignature],
            default => [],
        };
        if (
            $screen->origin !== 'guided'
            || $screen->type !== $input->type
            || $session->response !== null
            || $registration === null
            || $registration->paused
            || !in_array($registration->state, $allowedStates, true)
        ) {
            throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
        }

        if ($input->action === 'sign' || $input->action === 'acknowledge_review') {
            self::document($station, $session, $input);
        } elseif (($screen->payload->registration_public_id ?? null) !== $registration->public_id) {
            throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
        }
        if (
            $screen->type === 'confirmation'
            && ($screen->payload->submission_version ?? null) !== $registration->current_submission_version
        ) {
            throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
        }

        return $registration;
    }

    public static function apply(Registration $registration, stdClass $input): stdClass
    {
        return match ($input->action) {
            'submit_registration' => self::submit($registration, $input->values),
            'confirm' => self::confirm($registration),
            'request_correction' => GuidedRegistrationActions::correction($registration, null),
            'acknowledge_review' => self::acknowledge($registration),
            default => DeskInput::invalid('action'),
        };
    }

    private static function submit(Registration $registration, stdClass $values): stdClass
    {
        $version =
            (int) DB::table('registration_submissions')->where('registration_id', $registration->id)->max('version')
            + 1;
        DB::table('registration_submissions')->insert([
            'registration_id' => $registration->id,
            'version' => $version,
            'data' => json_encode($values, JSON_THROW_ON_ERROR),
            'submitted_at' => DeskState::now(),
            'review_status' => 'pending',
        ]);
        $registration->current_submission_version = $version;
        $registration->state = RegistrationState::UnderReview;

        return GuidedProgress::message(ScreenType::Waiting, 'wait_for_staff');
    }

    private static function confirm(Registration $registration): stdClass
    {
        GuidedProgress::submission($registration)->update(['review_status' => 'confirmed']);
        $registration->state = RegistrationState::Confirmed;

        return GuidedProgress::message(ScreenType::Waiting, 'wait_for_staff');
    }

    private static function acknowledge(Registration $registration): stdClass
    {
        $registration->state = RegistrationState::AwaitingSignature;
        $payload = GuidedProgress::grant(GuidedProgress::document($registration));
        $payload->intent = SignAgreement::intent();

        return GuidedProgress::screen(ScreenType::Signature, $payload);
    }

    public static function eligible(
        Workstation $station,
        ServiceSession $session,
        stdClass $input,
    ): Registration|IdempotencyOutcome {
        try {
            return self::validate($station, $session, $input);
        } catch (DeskError $error) {
            return IdempotencyOutcome::error($error->codeName);
        }
    }

    public static function record(
        Workstation $station,
        ServiceSession $session,
        Registration $registration,
        stdClass $response,
        stdClass $next,
    ): IdempotencyOutcome {
        $sourceId = $session->screen->screen_id;
        $session->last_response = (object) ['screen_id' => $sourceId, 'value' => $response];
        SessionEvents::record($session, $station, 'kiosk.response', [
            'screen_id' => $sourceId,
            'action' => $response->action,
        ]);
        GuidedProgress::finish($station, $session, $registration, $next);

        return IdempotencyOutcome::success(
            200,
            'kiosk_response',
            (object) [
                'screen_id' => $sourceId,
                'next_screen_id' => $next->screen_id,
            ],
        );
    }

    private static function document(Workstation $station, ServiceSession $session, stdClass $input): void
    {
        $ref = $session->screen->payload->document ?? null;
        if (
            !$ref instanceof stdClass
            || $ref->document_public_id !== $input->document_public_id
            || !is_string($ref->sha256)
            || !hash_equals($ref->sha256, $input->sha256)
            || $input->action === 'acknowledge_review' && $ref->pages !== $input->last_page
        ) {
            throw new DeskError('E-REVIEW-STALE', DeskState::active($session));
        }
        try {
            KioskDocumentGrant::resolve($station, $session->generation, $input->document_public_id, 'reviewed_pdf');
        } catch (DeskError) {
            throw new DeskError('E-STALE-SCREEN', DeskState::active($session));
        }
    }
}
