<?php

namespace App\Enums;

enum Custody: string
{
    case NotReceived = 'not_received';
    case Received = 'received';
    case ReturnedToMember = 'returned_to_member';
}
