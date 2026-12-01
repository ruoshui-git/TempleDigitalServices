<?php

namespace App\Enums;

enum VersionStatus: string
{
    case Pending = 'pending';
    case Current = 'current';
    case Superseded = 'superseded';
}
