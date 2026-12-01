<?php

namespace App\ServiceDesk;

use stdClass;

// The guided protocol distinguishes nullable drafts from complete registration fields.
// @mago-expect lint:cyclomatic-complexity
final class RegistrationInput
{
    public static function preset(mixed $value, bool $required = false): stdClass
    {
        $value = DeskInput::object($value, ['name', 'phone'], 'values');
        $value->name = $required
            ? DeskInput::text($value->name, 'values.name', 120)
            : DeskInput::nullableText($value->name, 'values.name', 120);
        $value->phone = $required
            ? DeskInput::phone($value->phone, 'values.phone')
            : DeskInput::nullableText($value->phone, 'values.phone', 25);

        return $value;
    }

    public static function registration(mixed $value, bool $draft): stdClass
    {
        $value = DeskInput::object(
            $value,
            [
                'name',
                'phone',
                'email',
                'address',
                'preferred_language',
                'emergency_contact',
                'consent_registration',
                'consent_contact',
            ],
            'values',
        );

        if ($value->emergency_contact !== null) {
            $value->emergency_contact = self::preset($value->emergency_contact, required: !$draft);
        }
        if (!in_array($value->preferred_language, $draft ? ['zh-CN', 'en', null] : ['zh-CN', 'en'], true)) {
            DeskInput::invalid('values.preferred_language');
        }
        if (!$draft && $value->consent_registration !== true) {
            DeskInput::invalid('values.consent_registration');
        }
        foreach (['consent_registration', 'consent_contact'] as $key) {
            if (!is_bool($value->{$key}) && (!$draft || $value->{$key} !== null)) {
                DeskInput::invalid('values.' . $key);
            }
        }
        $value->name = $draft
            ? DeskInput::nullableText($value->name, 'values.name', 120)
            : DeskInput::text($value->name, 'values.name', 120);
        $value->phone = $draft
            ? DeskInput::nullableText($value->phone, 'values.phone', 25)
            : DeskInput::phone($value->phone, 'values.phone');
        $value->email = DeskInput::nullableText($value->email, 'values.email', 254);
        if (!$draft && $value->email !== null && filter_var($value->email, FILTER_VALIDATE_EMAIL) === false) {
            DeskInput::invalid('values.email');
        }
        $value->address = DeskInput::nullableText($value->address, 'values.address', 240);

        return $value;
    }
}
