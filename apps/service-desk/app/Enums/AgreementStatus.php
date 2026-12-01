<?php

namespace App\Enums;

enum AgreementStatus: string
{
    case Prepared = 'prepared';
    case Superseded = 'superseded';
    case Signed = 'signed';
    case SignedSuperseded = 'signed_superseded';
}
