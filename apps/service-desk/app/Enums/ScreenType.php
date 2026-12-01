<?php

namespace App\Enums;

enum ScreenType: string
{
    case Welcome = 'welcome';
    case Waiting = 'waiting';
    case Text = 'text';
    case Document = 'document';
    case InfoRequest = 'info_request';
    case Confirmation = 'confirmation';
    case ExternalApp = 'external_app';
    case Completion = 'completion';
    case Signature = 'signature';
}
