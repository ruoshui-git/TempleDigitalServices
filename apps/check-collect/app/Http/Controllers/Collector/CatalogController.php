<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\JsonInput;
use App\CheckCollect\Services\Catalog;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CatalogController
{
    public function index(Request $request, string $catalog): Response
    {
        CheckCollectPolicy::admin($request->user());
        $purposes = $catalog === 'purposes';
        $sorts = $purposes ? ['sort', 'name_zh', 'name_en'] : ['name'];
        $page = PageQuery::read(
            $request,
            $sorts[0],
            [
                ...$sorts,
                ...array_map(static fn(string $column) => '-' . $column, $sorts),
            ],
            ['active' => ['in:true,false']],
        );
        $results = Tx::read(static fn() => (
            $purposes
                ? self::records(PurposeCategory::query(), $page, CheckView::category(...))
                : self::records(Location::query(), $page, CheckController::location(...))
        ));

        CheckRequest::rememberPage($request);

        return Inertia::render('Collector/Catalog', [
            ...$results,
            'catalog' => $catalog,
            'sort' => $page->sort,
            'active' => $page->filters['active'] ?? '',
        ]);
    }

    /**
     * @template T of Model
     * @param Builder<T> $query
     * @param Closure(T): array<string, mixed> $serialize
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int}
     */
    private static function records(Builder $query, PageQuery $page, Closure $serialize): array
    {
        $active = $page->filters['active'] ?? null;
        if ($active !== null) {
            $query->where('active', $active === 'true');
        }
        $total = $query->count();
        $items = $query
            ->orderBy($page->column(), $page->direction())
            ->orderBy('public_id')
            ->forPage($page->page, $page->perPage)
            ->get()
            ->map($serialize)
            ->values()
            ->all();

        return $page->envelope($items, $total);
    }

    public function save(Request $request, string $catalog, Catalog $service, ?string $id = null): RedirectResponse
    {
        $staff = CheckCollectPolicy::admin($request->user());
        $id = $id === null ? null : CheckController::scopeId($id);
        try {
            $input = $request->isJson() ? JsonInput::parse($request->getContent()) : $request->except('_token');
            match ($catalog) {
                'purposes' => $service->purpose($staff, $input, $id),
                default => $service->location($staff, $input, $id),
            };
        } catch (ValidationException $error) {
            if ($request->expectsJson()) {
                throw $error;
            }

            return back(303)->withErrors($error->errors());
        }

        Inertia::flash('collectorSaved', (string) __('collector.saved'));

        return back(303);
    }
}
