<?php

namespace App\Support;

enum IdempotencyAccess
{
    case Write;
    case ReplayOnly;
}
