<?php

namespace App\CheckCollect\Data;

final readonly class BatchInput
{
    private function __construct(
        public string $title,
        public string $reportHeading,
        public ?string $notes,
        public ?string $location,
    ) {}

    public static function from(mixed $input, bool $create = true): self
    {
        $keys = ['title', 'report_heading', 'notes'];
        if ($create) {
            $keys[] = 'location_public_id';
        }
        $input = Input::object($input, $keys);

        return new self(
            Input::text($input['title'], 'title', 120),
            Input::text($input['report_heading'], 'report_heading', 120),
            Input::optionalText($input['notes'], 'notes', 500, multiline: true),
            $create ? Input::id($input['location_public_id'], 'location_public_id') : null,
        );
    }

    /** @return array{title: string, report_heading: string, notes: ?string} */
    public function fields(): array
    {
        return ['title' => $this->title, 'report_heading' => $this->reportHeading, 'notes' => $this->notes];
    }
}
