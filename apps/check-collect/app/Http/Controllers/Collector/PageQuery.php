<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\Data\Input;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class PageQuery
{
    /**
     * @param array<string, mixed> $filters
     */
    private function __construct(
        public int $page,
        public int $perPage,
        public string $sort,
        public array $filters,
    ) {}

    /**
     * @param non-empty-list<string> $sorts
     * @param array<string, list<string>> $filters
     */
    public static function read(Request $request, string $defaultSort, array $sorts, array $filters = []): self
    {
        try {
            $query = Input::object(
                $request->query(),
                [],
                [
                    'page',
                    'per_page',
                    'sort',
                    ...($filters === [] ? [] : ['filter']),
                ],
                'query',
            );
            $rules = [
                'page' => ['sometimes', 'integer', 'between:1,9007199254740991'],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'sort' => ['sometimes', 'string', 'in:' . implode(',', $sorts)],
            ];
            if ($filters !== []) {
                $rules['filter'] = ['sometimes', 'array:' . implode(',', array_keys($filters))];
                foreach ($filters as $name => $fieldRules) {
                    $rules['filter.' . $name] = ['sometimes', ...$fieldRules];
                }
            }
            $validated = Validator::make($query, $rules)->validate();
        } catch (ValidationException $error) {
            if ($request->expectsJson()) {
                throw $error;
            }
            abort(422, (string) __('collector.invalid_query'));
        }

        return new self(
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 25),
            (string) ($validated['sort'] ?? $defaultSort),
            $validated['filter'] ?? [],
        );
    }

    public function direction(): string
    {
        return str_starts_with($this->sort, '-') ? 'desc' : 'asc';
    }

    public function column(): string
    {
        return ltrim($this->sort, '-');
    }

    /**
     * @template T
     * @param list<T> $items
     * @return array{items: list<T>, page: int, per_page: int, total: int}
     */
    public function envelope(array $items, int $total): array
    {
        return ['items' => $items, 'page' => $this->page, 'per_page' => $this->perPage, 'total' => $total];
    }
}
