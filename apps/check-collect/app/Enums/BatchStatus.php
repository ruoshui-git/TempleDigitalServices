<?php

namespace App\Enums;

enum BatchStatus: string
{
    case Open = 'open';
    case Prepared = 'prepared';
    case Submitted = 'submitted';
}
