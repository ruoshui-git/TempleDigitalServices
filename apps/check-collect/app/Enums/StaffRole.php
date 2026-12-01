<?php

namespace App\Enums;

enum StaffRole: string
{
    case Collector = 'collector';
    case Secretary = 'secretary';
    case Admin = 'admin';
}
