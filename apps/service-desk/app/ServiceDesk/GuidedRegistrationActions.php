<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState as State;
use App\Enums\ScreenType;
use App\Models\Registration;
use App\Models\ServiceSession;
use stdClass;

final class GuidedRegistrationActions
{
    public static function guard(Registration $registration, ServiceSession $session, string $action): void
    {
        $state = $registration->state;
        $allowed = match ($action) {
            'approve' => $state === State::UnderReview,
            'request_correction' => in_array($state, [State::UnderReview, State::AwaitingConfirmation], true),
            'correct_signed', 'complete' => $state === State::Signed,
            'present_document' => $state === State::AgreementPrepared,
            'cancel' => $state !== State::Completed && $state !== State::Cancelled,
            default => false,
        };
        if (!$allowed || $registration->paused && $action !== 'cancel') {
            throw new DeskError('E-TRANSITION', DeskState::staff($session));
        }
    }

    public static function approve(Registration $registration): stdClass
    {
        GuidedProgress::submission($registration)->update(['review_status' => 'approved']);
        $registration->state = State::AwaitingConfirmation;

        return GuidedProgress::screen(ScreenType::Confirmation, (object) [
            'registration_public_id' => $registration->public_id,
            'submission_version' => $registration->current_submission_version,
            'values' => GuidedProgress::values($registration),
        ]);
    }

    public static function correction(Registration $registration, ?string $note): stdClass
    {
        if ($registration->state === State::Signed) {
            $document = GuidedProgress::document($registration);
            $document->status = AgreementStatus::SignedSuperseded;
            $document->save();
            $registration->current_document_version = null;
        }
        GuidedProgress::submission($registration)->update([
            'review_status' => 'correction_requested',
            'review_note' => $note,
        ]);
        $registration->state = State::CorrectionRequested;

        return GuidedProgress::info($registration, GuidedProgress::values($registration), $note);
    }

    public static function presentDocument(Registration $registration): stdClass
    {
        $registration->state = State::DocumentReview;

        return GuidedProgress::screen(
            ScreenType::Document,
            GuidedProgress::grant(GuidedProgress::document($registration)),
        );
    }

    public static function complete(Registration $registration): stdClass
    {
        $registration->state = State::Completed;
        $registration->ended_at = DeskState::now();

        return GuidedProgress::message(ScreenType::Completion, 'completed');
    }

    public static function cancel(Registration $registration): stdClass
    {
        SessionRecords::cancelRegistration($registration);

        return Presentations::manual(ScreenType::Welcome, new stdClass());
    }
}
