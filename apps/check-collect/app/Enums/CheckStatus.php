<?php

namespace App\Enums;

enum CheckStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case OnHold = 'on_hold';
    case CorrectionRequired = 'correction_required';
    case ReplacementRequired = 'replacement_required';
    case Accepted = 'accepted';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return $this === self::Returned || $this === self::Cancelled;
    }
}
