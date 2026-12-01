<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

final class AuditController
{
    private const array FILTERS = [
        'actor_type' => ['actor_type', '='],
        'action' => ['action', '='],
        'subject_type' => ['subject_type', '='],
        'subject_public_id' => ['subject_public_id', '='],
        'from' => ['created_at', '>='],
        'to' => ['created_at', '<='],
    ];

    public function __invoke(Request $request): Response
    {
        if (array_diff(array_keys($request->query()), ['filter', 'page', 'per_page', 'sort']) !== []) {
            throw ValidationException::withMessages(['query' => __('validation.array', ['attribute' => 'query'])]);
        }
        $parameters = $request->validate([
            'filter' => ['sometimes', 'array:actor_type,action,subject_type,subject_public_id,from,to'],
            'filter.actor_type' => ['nullable', 'in:staff,member,kiosk,system'],
            'filter.action' => ['nullable', 'string', 'max:80'],
            'filter.subject_type' => ['nullable', 'string', 'max:80'],
            'filter.subject_public_id' => ['nullable', 'regex:/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/'],
            'filter.from' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'filter.to' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'sort' => ['sometimes', 'in:created_at,-created_at'],
        ]);
        $filters = $parameters['filter'] ?? [];
        $events = DB::table('audit_events');
        foreach ($filters as $name => $value) {
            if ($value === null) {
                continue;
            }
            [$column, $operator] = self::FILTERS[$name];
            $events->where($column, $operator, $value);
        }
        $page = $events
            ->orderBy('created_at', ($parameters['sort'] ?? null) === 'created_at' ? 'asc' : 'desc')
            ->orderByDesc('id')
            ->paginate(perPage: (int) ($parameters['per_page'] ?? 25), page: (int) ($parameters['page'] ?? 1));

        return Inertia::render('Audit', [
            'items' => $page->getCollection()->map(self::event(...))->all(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /** @return array<string, mixed> */
    private static function event(stdClass $row): array
    {
        return [
            'actor_type' => $row->actor_type,
            'actor_public_id' => Str::isUlid($row->actor_id) ? $row->actor_id : null,
            'action' => $row->action,
            'subject_type' => $row->subject_type,
            'subject_public_id' => $row->subject_public_id,
            'changes' => json_decode($row->changes, flags: JSON_THROW_ON_ERROR),
            'reason_code' => $row->reason,
            'request_id' => $row->request_id,
            'created_at' => $row->created_at,
        ];
    }
}
