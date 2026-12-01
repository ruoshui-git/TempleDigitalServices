<?php

namespace App\Enums;

enum GrantCredential: string
{
    case Link = 'link';
    case Cookie = 'cookie';
}
