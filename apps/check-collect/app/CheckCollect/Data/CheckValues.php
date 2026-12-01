<?php

namespace App\CheckCollect\Data;

use App\Models\PurposeCategory;

final class CheckValues
{
    private const array MEMBER = [
        'member_name',
        'payer_name',
        'contact',
        'check_number',
        'check_date',
        'amount',
        'notes',
        'purpose_category_id',
    ];
    private const array STAFF = [
        'member_name',
        'payer_name',
        'contact',
        'check_number',
        'check_date',
        'amount',
        'notes',
        'purpose',
        'staff_notes',
    ];
    public const array MATERIAL = [
        'member_name',
        'payer_name',
        'check_number',
        'check_date',
        'amount',
        'purpose',
        'front',
        'back',
    ];
    public const array PURPOSE = ['purpose_category_id', 'purpose_label_zh', 'purpose_label_en', 'custom_purpose'];

    /** @return array<string, int|string|null> */
    public static function empty(): array
    {
        return array_fill_keys([
            'member_name',
            'payer_name',
            'contact',
            'check_number',
            'check_date',
            'amount_cents',
            'purpose_category_id',
            'custom_purpose',
            'notes',
            'staff_notes',
        ], null);
    }

    /** @return array<string, int|string|null> */
    public static function member(mixed $input): array
    {
        return self::normalize(Input::object($input, [], self::MEMBER));
    }

    /** @return array<string, int|string|null> */
    public static function staff(mixed $input): array
    {
        return self::normalize(Input::object($input, self::STAFF));
    }

    /** @return array<string, int|string|null> */
    public static function staged(mixed $input): array
    {
        $data = Input::object($input, [], array_slice(self::MATERIAL, 0, 6), 'changes');
        if ($data === []) {
            Input::invalid('changes');
        }

        return self::normalize($data);
    }

    /** @return array<string, int|string|null> */
    public static function notes(mixed $input): array
    {
        return self::normalize(Input::object($input, ['contact', 'notes', 'staff_notes']));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, int|string|null>
     */
    private static function normalize(array $input): array
    {
        $data = [];
        foreach ($input as $key => $value) {
            if ($key === 'purpose') {
                $purpose = self::purposeChoice($value);
                $data['purpose_category_id'] = $purpose['purpose_category_id'];
                $data['custom_purpose'] = $purpose['custom_purpose'];
                continue;
            }
            if ($key === 'amount') {
                $data['amount_cents'] = CheckFormat::cents($value);
                continue;
            }
            $data[$key] = match ($key) {
                'member_name' => Input::text($value, $key, 120),
                'payer_name' => Input::optionalText($value, $key, 120),
                'contact' => Input::optionalText($value, $key, 200),
                'notes', 'staff_notes' => Input::optionalText($value, $key, 500, multiline: true),
                'check_number' => CheckFormat::checkNumber($value),
                'check_date' => CheckFormat::checkDate($value),
                'purpose_category_id' => Input::id($value, $key),
                default => Input::invalid($key),
            };
        }

        return $data;
    }

    /** @return array{purpose_category_id: ?string, custom_purpose: ?string} */
    public static function purposeChoice(mixed $input): array
    {
        $choice = Input::object($input, ['kind'], ['purpose_category_id', 'label'], 'purpose');

        return match ($choice['kind']) {
            'category' => [
                'purpose_category_id' => Input::id(
                    Input::object($choice, ['kind', 'purpose_category_id'], field: 'purpose')['purpose_category_id'],
                    'purpose_category_id',
                ),
                'custom_purpose' => null,
            ],
            'custom' => [
                'purpose_category_id' => null,
                'custom_purpose' => Input::text(
                    Input::object($choice, ['kind', 'label'], field: 'purpose')['label'],
                    'label',
                    120,
                ),
            ],
            default => Input::invalid('purpose.kind'),
        };
    }

    /** @return array{purpose_category_id: ?string, purpose_label_zh: string, purpose_label_en: string, custom_purpose: ?string} */
    public static function purpose(?PurposeCategory $category, ?string $custom): array
    {
        return [
            'purpose_category_id' => $category?->public_id,
            'purpose_label_zh' => $category->name_zh ?? $custom ?? Input::invalid('purpose'),
            'purpose_label_en' => $category->name_en ?? $custom ?? Input::invalid('purpose'),
            'custom_purpose' => $custom,
        ];
    }
}
