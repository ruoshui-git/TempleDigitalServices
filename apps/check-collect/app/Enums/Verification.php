<?php

namespace App\Enums;

enum Verification: string
{
    case Unverified = 'unverified';
    case Verified = 'verified';
    case Discrepancy = 'discrepancy';
}
