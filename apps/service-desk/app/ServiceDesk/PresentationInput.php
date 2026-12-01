<?php

namespace App\ServiceDesk;

use App\Enums\ScreenType;
use stdClass;

final class PresentationInput
{
    public static function read(stdClass $input): ScreenType
    {
        DeskInput::object($input, ['expected_revision', 'reason', 'type', 'payload']);
        $type = is_string($input->type) ? ScreenType::tryFrom($input->type) : null;
        if ($type === null || $type === ScreenType::Signature) {
            DeskInput::invalid('type');
        }

        $input->payload = match ($type) {
            ScreenType::Welcome => DeskInput::object($input->payload, [], 'payload'),
            ScreenType::Waiting => self::waiting($input->payload),
            ScreenType::InfoRequest => self::info($input->payload),
            ScreenType::Document => self::document($input->payload),
            ScreenType::ExternalApp => self::external($input->payload),
            default => self::headingAndBody($input->payload),
        };

        return $type;
    }

    private static function headingAndBody(mixed $value): stdClass
    {
        $value = DeskInput::object($value, ['heading', 'body'], 'payload');

        return (object) [
            'heading' => DeskInput::bilingual($value->heading, 'heading', 120),
            'body' => DeskInput::bilingual($value->body, 'body', 2000, multiline: true),
        ];
    }

    private static function waiting(mixed $value): stdClass
    {
        $value = DeskInput::object($value, ['message'], 'payload');
        $value->message = $value->message === null ? null : DeskInput::bilingual($value->message, 'message', 240);

        return $value;
    }

    private static function info(mixed $value): stdClass
    {
        $value = DeskInput::object($value, ['heading', 'prefill'], 'payload');
        $value->heading = DeskInput::bilingual($value->heading, 'heading', 120);
        $value->prefill = RegistrationInput::preset($value->prefill);

        return $value;
    }

    private static function document(mixed $value): stdClass
    {
        $value = DeskInput::object($value, ['document_public_id', 'title'], 'payload');
        DeskInput::id($value->document_public_id, 'document_public_id');
        $value->title = DeskInput::bilingual($value->title, 'title', 120);

        return $value;
    }

    private static function external(mixed $value): stdClass
    {
        $value = DeskInput::object($value, ['app_key'], 'payload');
        if (!is_string($value->app_key) || preg_match('/\A[a-z][a-z0-9-]{0,39}\z/', $value->app_key) !== 1) {
            DeskInput::invalid('app_key');
        }

        return $value;
    }
}
