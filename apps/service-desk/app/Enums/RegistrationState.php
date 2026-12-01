<?php

namespace App\Enums;

enum RegistrationState: string
{
    case Collecting = 'collecting';
    case UnderReview = 'under_review';
    case CorrectionRequested = 'correction_requested';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Confirmed = 'confirmed';
    case AgreementPrepared = 'agreement_prepared';
    case DocumentReview = 'document_review';
    case AwaitingSignature = 'awaiting_signature';
    case Signed = 'signed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function awaitsKiosk(): bool
    {
        return match ($this) {
            self::Collecting,
            self::CorrectionRequested,
            self::AwaitingConfirmation,
            self::DocumentReview,
            self::AwaitingSignature,
                => true,
            default => false,
        };
    }
}
