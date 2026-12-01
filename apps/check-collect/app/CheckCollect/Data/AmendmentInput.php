<?php

namespace App\CheckCollect\Data;

final readonly class AmendmentInput
{
    /** @param list<array{check_public_id: string, field: string, before: mixed, after: mixed}> $deltas */
    private function __construct(
        public int $base,
        public string $reason,
        public array $deltas,
    ) {}

    public static function from(mixed $input): self
    {
        $input = Input::object($input, ['expected_base_revision', 'reason', 'deltas']);
        $base = Input::integer($input['expected_base_revision'], 'expected_base_revision');
        $reason = Input::text($input['reason'], 'reason', 500);
        $deltas = $input['deltas'];
        if (!is_array($deltas) || !array_is_list($deltas) || count($deltas) < 1 || count($deltas) > 100) {
            Input::invalid('deltas');
        }
        $validated = [];
        $seen = [];
        foreach ($deltas as $index => $item) {
            $prefix = 'deltas.' . $index;
            $delta = Input::object($item, ['check_public_id', 'field', 'before', 'after'], field: $prefix);
            $check = Input::id($delta['check_public_id'], $prefix . '.check_public_id');
            $field = $delta['field'];
            [$before, $after] = match ($field) {
                'amount_cents' => [
                    Input::integer($delta['before'], $prefix . '.before', max: 100_000_000),
                    Input::integer($delta['after'], $prefix . '.after', max: 100_000_000),
                ],
                'notes' => [
                    self::beforeNotes($delta['before'], $prefix . '.before'),
                    Input::optionalText($delta['after'], $prefix . '.after', 500, multiline: true),
                ],
                'purpose' => [
                    self::purposeBefore($delta['before'], $prefix . '.before'),
                    self::purposeAfter($delta['after']),
                ],
                default => Input::invalid($prefix . '.field'),
            };
            $key = $check . ':' . $field;
            if (isset($seen[$key])) {
                Input::invalid($prefix . '.field');
            }
            $seen[$key] = true;
            $validated[] = ['check_public_id' => $check, 'field' => $field, 'before' => $before, 'after' => $after];
        }

        return new self($base, $reason, $validated);
    }

    private static function beforeNotes(mixed $value, string $field): ?string
    {
        Input::optionalText($value, $field, 500, multiline: true);

        return $value;
    }

    /** @return array<string, ?string> */
    private static function purposeBefore(mixed $value, string $field): array
    {
        $before = Input::object($value, CheckValues::PURPOSE, field: $field);
        if ($before['purpose_category_id'] !== null) {
            Input::id($before['purpose_category_id'], $field);
        }
        foreach (['purpose_label_zh', 'purpose_label_en'] as $key) {
            Input::text($before[$key], $field, 120);
        }
        if ($before['custom_purpose'] !== null) {
            Input::text($before['custom_purpose'], $field, 120);
        }

        return $before;
    }

    /** @return array<string, string> */
    private static function purposeAfter(mixed $value): array
    {
        $choice = CheckValues::purposeChoice($value);

        return (
            $choice['purpose_category_id'] !== null
                ? ['kind' => 'category', 'purpose_category_id' => $choice['purpose_category_id']]
                : ['kind' => 'custom', 'label' => (string) $choice['custom_purpose']]
        );
    }

    /** @return array<string, mixed> */
    public function fingerprint(): array
    {
        return ['expected_base_revision' => $this->base, 'reason' => $this->reason, 'deltas' => $this->deltas];
    }
}
