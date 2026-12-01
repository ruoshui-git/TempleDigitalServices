<?php

namespace App\CheckCollect\Reports;

use App\CheckCollect\Data\Input;
use App\Enums\BatchStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

// Filters, paging, and aggregation describe the same listing query.
// @mago-expect lint:cyclomatic-complexity
final class BatchPages
{
    private const array SORTS = [
        'title' => 'title',
        'code' => 'code',
        'status' => 'status',
        'amount_cents' => 'amount_cents',
        'submitted_at' => 'submitted_at',
        'created_at' => 'public_id',
    ];

    /** @return array<string, mixed> */
    public static function listing(Request $request, bool $secretary = false): array
    {
        $input = $request->query();
        $parameters = validator($input, [
            'filter' => ['sometimes', 'array:status,location_id,date_from,date_to,q'],
            'filter.status' => ['nullable', Rule::enum(BatchStatus::class)],
            'filter.location_id' => ['nullable', 'regex:/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/'],
            'filter.date_from' => ['nullable', 'date_format:Y-m-d'],
            'filter.date_to' => ['nullable', 'date_format:Y-m-d'],
            'filter.q' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'between:1,9007199254740991'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'sort' => [
                'sometimes',
                Rule::in([
                    ...array_keys(self::SORTS),
                    ...array_map(static fn(string $key): string => '-' . $key, array_keys(self::SORTS)),
                ]),
            ],
        ]);
        if (array_diff(array_keys($input), ['filter', 'page', 'per_page', 'sort']) !== []) {
            Input::invalid('query');
        }
        $parameters = $parameters->validate();

        $query = DB::query()->fromSub(self::query($secretary), 'batch_rows');
        self::filter($query, $parameters['filter'] ?? []);
        $sort = $parameters['sort'] ?? '-created_at';
        $column = self::SORTS[ltrim($sort, '-')];
        $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
        if ($column !== 'public_id' && $column !== 'code') {
            $query->orderBy('public_id');
        }
        $page = $query->paginate(
            perPage: (int) ($parameters['per_page'] ?? 25),
            page: (int) ($parameters['page'] ?? 1),
        );

        return [
            'items' => $page->getCollection()->map(self::row(...))->all(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }

    private static function query(bool $secretary): Builder
    {
        $latest = DB::table('batch_handovers')
            ->selectRaw('batch_id, MAX(report_revision) AS effective_revision')
            ->groupBy('batch_id');
        $query = DB::table('batches AS b')
            ->join('locations AS location', 'location.id', '=', 'b.location_id')
            ->leftJoinSub($latest, 'h', 'h.batch_id', '=', 'b.id')
            ->leftJoin('batch_reports AS r', static function (JoinClause $join): void {
                $join->on('r.batch_id', '=', 'b.id')->on('r.report_revision', '=', 'h.effective_revision');
            })
            ->select('b.public_id', 'b.code', 'b.title', 'b.report_heading', 'b.notes', 'b.status', 'b.revision')
            ->addSelect('b.submitted_at', 'h.effective_revision', 'location.public_id AS location_public_id');

        if ($secretary) {
            $query->where('b.status', BatchStatus::Submitted->value);
        } else {
            $checks = DB::table('checks')
                ->whereNotNull('batch_id')
                ->groupBy('batch_id')
                ->selectRaw(
                    'batch_id, COUNT(*) AS count, SUM(amount_cents) AS amount_cents, MIN(check_date) AS date_from, MAX(check_date) AS date_to',
                );
            $query->leftJoinSub($checks, 'c', 'c.batch_id', '=', 'b.id');
        }
        foreach (['count', 'amount_cents', 'date_from', 'date_to'] as $field) {
            $effective = "json_extract(r.manifest, '$.totals.{$field}')";
            $source = $secretary ? $effective : "CASE WHEN r.manifest IS NULL THEN c.{$field} ELSE {$effective} END";
            if (in_array($field, ['count', 'amount_cents'], true)) {
                $source = "COALESCE({$source}, 0)";
            }
            $query->selectRaw("{$source} AS {$field}");
        }

        return $query;
    }

    /** @param array<string, string|null> $filters */
    private static function filter(Builder $query, array $filters): void
    {
        // The outer query filters the computed range, including the effective report for submitted batches.
        foreach (['status' => 'status', 'location_id' => 'location_public_id'] as $name => $column) {
            if (($filters[$name] ?? null) === null) {
                continue;
            }
            $query->where($column, $filters[$name]);
        }
        if (($filters['date_from'] ?? null) !== null) {
            $query->where('date_to', '>=', $filters['date_from']);
        }
        if (($filters['date_to'] ?? null) !== null) {
            $query->where('date_from', '<=', $filters['date_to']);
        }
        $search = mb_strtolower(trim($filters['q'] ?? ''));
        if ($search !== '') {
            // SQLite lower() is ASCII-only, while these titles may also contain accented Latin text.
            $pdo = DB::connection()->getPdo();
            if ($pdo instanceof \Pdo\Sqlite) {
                $pdo->createFunction('tds_lower', mb_strtolower(...), 1, \Pdo\Sqlite::DETERMINISTIC);
            }
            $query->where(static function (Builder $group) use ($search): void {
                foreach (['code', 'title', 'report_heading'] as $field) {
                    $group->orWhereRaw("instr(tds_lower({$field}), ?) > 0", [$search]);
                }
            });
        }
    }

    /** @return array<string, mixed> */
    private static function row(stdClass $row): array
    {
        $data = (array) $row;
        $totals = array_intersect_key($data, array_flip(['count', 'amount_cents', 'date_from', 'date_to']));

        return [...array_diff_key($data, $totals), 'totals' => $totals];
    }
}
