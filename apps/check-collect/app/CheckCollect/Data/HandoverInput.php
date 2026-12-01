<?php

namespace App\CheckCollect\Data;

final readonly class HandoverInput
{
    private function __construct(
        public int $selected,
        public ?int $expected,
    ) {}

    public static function from(mixed $value, bool $initial = false): self
    {
        $required = ['selected_revision', 'confirmation'];
        if ($initial) {
            $required[] = 'expected_revision';
        }
        $data = Input::object($value, $required);
        Input::intent($data['confirmation'], 'confirmation');

        return new self(
            Input::integer($data['selected_revision'], 'selected_revision'),
            $initial ? Input::integer($data['expected_revision'], 'expected_revision') : null,
        );
    }

    /** @return array<string, int|bool> */
    public function fingerprint(): array
    {
        $data = ['selected_revision' => $this->selected, 'confirmation' => true];
        if ($this->expected !== null) {
            $data['expected_revision'] = $this->expected;
        }

        return $data;
    }
}
