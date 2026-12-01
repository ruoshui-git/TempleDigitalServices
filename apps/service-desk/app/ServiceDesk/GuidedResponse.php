<?php

namespace App\ServiceDesk;

use App\Enums\RegistrationState;
use App\Models\ServiceSession;
use App\Models\Workstation;
use stdClass;

// The guided slice will use these checks before it applies any registration mutation.
// @mago-expect lint:cyclomatic-complexity
final class GuidedResponse
{
    public static function validate(Workstation $station, ServiceSession $session, stdClass $input): void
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
