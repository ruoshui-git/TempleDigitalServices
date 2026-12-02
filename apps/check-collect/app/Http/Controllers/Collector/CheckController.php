<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckView;
use App\Enums\CheckStatus;
use App\Enums\Custody;
use App\Enums\Verification;
use App\Models\Batch;
use App\Models\Check;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

// Keep the workspace filters and their authorization next to the read endpoints.
// @mago-expect lint:cyclomatic-complexity
final class CheckController
{
    private const array SORTS = [
        'check_number',
        'check_date',
        'amount_cents',
        'submitted_at',
        'status',
        'member_name',
        'payer_name',
    ];
    private const string ULID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';
    private const array FILTER_COLUMNS = [
        'status' => ['status', '='],
        'custody' => ['custody', '='],
        'verification' => ['verification', '='],
        'date_from' => ['check_date', '>='],
        'date_to' => ['check_date', '<='],
        'amount_min' => ['amount_cents', '>='],
        'amount_max' => ['amount_cents', '<='],
        'source' => ['source', '='],
    ];

    public function index(Request $request): Response
    {
        CheckCollectPolicy::collector($request->user());
        $page = PageQuery::read(
            $request,
            'check_number',
            [
                ...self::SORTS,
                ...array_map(static fn(string $field) => '-' . $field, self::SORTS),
            ],
            [
                'status' => ['in:' . implode(',', array_column(CheckStatus::cases(), 'value'))],
                'custody' => ['in:' . implode(',', array_column(Custody::cases(), 'value'))],
                'verification' => ['in:' . implode(',', array_column(Verification::cases(), 'value'))],
                'purpose_id' => ['regex:' . self::ULID],
                'batch_id' => ['regex:' . self::ULID],
                'date_from' => ['date_format:Y-m-d', 'not_regex:/^0000/'],
                'date_to' => ['date_format:Y-m-d', 'not_regex:/^0000/'],
                'amount_min' => ['integer', 'between:0,9007199254740991'],
                'amount_max' => ['integer', 'between:0,9007199254740991'],
                'source' => ['in:member,staff'],
                'q' => ['string', 'max:120', 'regex:/\A[^\x00\r\n]*\z/u'],
                'possible_duplicate' => ['in:true,false'],
            ],
        );
        $props = Tx::read(static function () use ($page): array {
            $checks = self::filtered($page);
            $column = $page->column() === 'check_number' ? 'check_number_sort' : $page->column();
            $total = $checks->count();
            $items = $checks
                ->orderByRaw($column . ' IS NULL')
                ->orderBy($column, $page->direction())
                ->orderBy('public_id')
                ->forPage($page->page, $page->perPage)
                ->get()
                ->map(CheckView::row(...))
                ->values()
                ->all();

            return [
                ...$page->envelope($items, $total),
                'counters' => self::counters(),
                'sort' => $page->sort,
                'filters' => (object) $page->filters,
                'purposes' => self::purposes(),
                'batches' => Batch::query()
                    ->join('locations', 'locations.id', '=', 'batches.location_id')
                    ->orderBy('batches.title')
                    ->orderBy('batches.code')
                    ->get([
                        'batches.public_id',
                        'batches.title',
                        'batches.code',
                        'batches.status',
                        'batches.revision',
                        'locations.public_id as location_public_id',
                    ]),
                'displayTimezone' => config('app.display_timezone'),
            ];
        });

        CheckRequest::rememberPage($request);

        return Inertia::render('Collector/Workspace', $props);
    }

    public function create(Request $request): Response
    {
        CheckCollectPolicy::collector($request->user());

        CheckRequest::rememberPage($request);

        return Inertia::render('Collector/QuickEntry', [
            'purposes' => self::purposes(activeOnly: true),
            'locations' => Location::query()
                ->where('active', true)
                ->orderBy('name')
                ->orderBy('public_id')
                ->get()
                ->map(self::location(...))
                ->all(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        CheckCollectPolicy::collector($request->user());
        $page = PageQuery::read($request, '-seq', ['seq', '-seq']);

        return self::json(Tx::read(static function () use ($request, $id, $page): array {
            $check = CheckCollectPolicy::check($request->user(), self::scopeId($id));

            return CheckView::detail($check, $page->page, $page->perPage, $page->sort === 'seq');
        }));
    }

    public static function scopeId(string $id): string
    {
        return preg_match(self::ULID, $id) === 1 ? $id : ContractError::Scope->fail();
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    /** @return list<array<string, mixed>> */
    private static function purposes(bool $activeOnly = false): array
    {
        return PurposeCategory::query()
            ->when($activeOnly, static fn(Builder $query) => $query->where('active', true))
            ->orderBy('sort')
            ->orderBy('public_id')
            ->get()
            ->map(CheckView::category(...))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public static function location(Location $location): array
    {
        return [
            'public_id' => $location->public_id,
            'name' => $location->name,
            'slug' => $location->slug,
            'active' => $location->active,
            'required' => ['front' => $location->front_required, 'back' => $location->back_required],
        ];
    }

    /** @return Builder<Check> */
    private static function filtered(PageQuery $page): Builder
    {
        $query = Check::query();
        foreach (self::FILTER_COLUMNS as $field => [$column, $operator]) {
            if (($value = $page->filters[$field] ?? null) === null) {
                continue;
            }
            $query->where($column, $operator, $value);
        }
        if (($page->filters['purpose_id'] ?? null) !== null) {
            $query->whereIn('purpose_category_id', PurposeCategory::query()
                ->select('id')
                ->where('public_id', $page->filters['purpose_id']));
        }
        if (($page->filters['batch_id'] ?? null) !== null) {
            $query->whereIn('batch_id', Batch::query()->select('id')->where('public_id', $page->filters['batch_id']));
        }
        if (($page->filters['possible_duplicate'] ?? null) !== null) {
            $query->where(static function (Builder $checks) use ($page): void {
                if ($page->filters['possible_duplicate'] === 'true') {
                    $checks->whereNotNull('possible_duplicate_of_id')->whereNull('duplicate_dismissed_by');
                    return;
                }
                $checks->whereNull('possible_duplicate_of_id')->orWhereNotNull('duplicate_dismissed_by');
            });
        }
        if (($page->filters['q'] ?? null) !== null) {
            self::search($query, (string) $page->filters['q']);
        }

        return $query;
    }

    /** @param Builder<Check> $query */
    private static function search(Builder $query, string $needle): void
    {
        $pdo = DB::connection()->getPdo();
        $fold = static fn(?string $value): ?string => $value === null
            ? null
            : mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
        if (!$pdo instanceof \Pdo\Sqlite) {
            throw new \LogicException('Check search requires the SQLite PDO driver.');
        }
        $pdo->createFunction('collector_fold', $fold, 1);
        $term = $fold($needle);
        $query->where(static function (Builder $matches) use ($needle, $term): void {
            $matches->whereRaw('instr(collector_fold(member_name), ?) > 0', [
                $term,
            ])->orWhereRaw('instr(collector_fold(payer_name), ?) > 0', [$term]);
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{4}-?[0-9A-HJKMNP-TV-Z]{4}\z/i', $needle) === 1) {
                $matches->orWhereRaw('substr(public_id, -8) = ?', [strtoupper(str_replace('-', '', $needle))]);
            }
        });
    }

    /** @return array<string, int> */
    private static function counters(): array
    {
        $live = Check::query()->whereNotIn('status', ['returned', 'cancelled']);
        return [
            'awaiting_physical' => Check::query()
                ->where('status', 'submitted')
                ->where('custody', 'not_received')
                ->count(),
            'awaiting_verification' => (clone $live)
                ->where('custody', 'received')
                ->where('verification', 'unverified')
                ->count(),
            'discrepancies' => (clone $live)->where('verification', 'discrepancy')->count(),
            'possible_duplicates' => (clone $live)
                ->whereNotNull('possible_duplicate_of_id')
                ->whereNull('duplicate_dismissed_by')
                ->count(),
            'staff_created' => Check::query()->where('source', 'staff')->where('status', '!=', 'draft')->count(),
        ];
    }
}
