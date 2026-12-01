<?php

namespace App\ServiceDesk;

use stdClass;

final class SessionInput
{
    public static function generation(stdClass $input): int
    {
        return DeskInput::integer($input->expected_generation, 'expected_generation', 0);
    }

    public static function revision(stdClass $input): int
    {
        return DeskInput::integer($input->expected_revision, 'expected_revision');
    }

    public static function reason(stdClass $input): ?string
    {
        return DeskInput::nullableText($input->reason, 'reason', 500);
    }
}
