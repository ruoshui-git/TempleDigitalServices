<?php

namespace App\Enums;

enum ServiceSessionStatus: string
{
    case Active = 'active';
    case Ended = 'ended';
}
