<?php

namespace App\Enums;

enum GrantKind: string
{
    case Draft = 'draft';
    case Receipt = 'receipt';
    case Correction = 'correction';
    case Replacement = 'replacement';
}
