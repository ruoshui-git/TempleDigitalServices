<?php

namespace App\ServiceDesk;

use App\Enums\StaffRole;
use App\Models\AgreementDocument;
use App\Models\ServiceSession;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class History
{
    private const array EVENT_FIELDS = [
        'session.started' => ['generation', 'reason_code'],
        'session.ended' => ['generation', 'reason_code', 'reason'],
        'session.takeover' => ['generation', 'reason_code', 'reason'],
        'workstation.reset' => ['generation', 'reason_code', 'reason'],
        'screen.presented' => ['screen_id', 'type', 'origin'],
        'registration.transition' => ['registration_public_id', 'state', 'revision', 'paused'],
        'kiosk.response' => ['screen_id', 'action'],
        'external.launched' => ['screen_id', 'app_key'],
        'external.return_requested' => ['screen_id', 'app_key'],
        'external.completed' => ['screen_id', 'app_key'],
    ];

    private const array FILTERS = [
        'workstation_id' => ['workstation_id', '='],
        'status' => ['status', '='],
        'started_from' => ['started_at', '>='],
        'started_to' => ['started_at', '<='],
    ];

    /** @return array<string, mixed> */
    public static function sessions(Request $request, User $actor): array
    {
        $params = self::parameters($request, [
            'sort' => ['sometimes', 'in:started_at,-started_at,ended_at,-ended_at,status,-status'],
            'filter' => ['sometimes', 'array:workstation_id,status,started_from,started_to'],
            'filter.workstation_id' => ['sometimes', 'regex:/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/'],
            'filter.status' => ['sometimes', 'in:active,ended'],
            'filter.started_from' => ['sometimes', 'date_format:Y-m-d H:i:s'],
            'filter.started_to' => ['sometimes', 'date_format:Y-m-d H:i:s'],
        ]);
        $sessions = ServiceSession::query()->with(['workstation', 'employee']);
        if ($actor->role !== StaffRole::Admin) {
            $sessions->where('employee_id', $actor->id);
        }
        foreach ($params['filter'] ?? [] as $key => $value) {
            [$column, $operator] = self::FILTERS[$key];
            if ($key === 'workstation_id') {
                $sessions->whereRelation('workstation', 'public_id', $value);
                continue;
            }
            $sessions->where($column, $operator, $value);
        }
        [$column, $direction] = self::sort($params['sort'] ?? '-started_at');
        $page = $sessions
            ->orderBy($column, $direction)
            ->orderBy('public_id')
            ->paginate(perPage: (int) ($params['per_page'] ?? 25), page: (int) ($params['page'] ?? 1));

        return self::envelope($page, SessionRecords::summary(...));
    }

    /** @return array<string, mixed> */
    public static function timeline(Request $request, ServiceSession $session): array
    {
        $params = self::parameters($request, [
            'sort' => ['sometimes', 'in:seq,-seq'],
            'filter' => ['sometimes', 'array:type'],
            'filter.type' => ['sometimes', Rule::in(array_keys(self::EVENT_FIELDS))],
        ]);
        $events = DB::table('session_events')
            ->where('session_id', $session->id)
            ->whereIn('type', array_keys(self::EVENT_FIELDS));
        $events->when($params['filter']['type'] ?? null, static fn(
            Builder $query,
            string $type,
        ): Builder => $query->where('type', $type));
        [$column, $direction] = self::sort($params['sort'] ?? '-seq');
        $page = $events->orderBy($column, $direction)->paginate(
            perPage: (int) ($params['per_page'] ?? 25),
            page: (int) ($params['page'] ?? 1),
        );

        return self::envelope($page, self::event(...));
    }

    /** @return list<array<string, mixed>> */
    public static function documents(ServiceSession $session): array
    {
        return AgreementDocument::query()
            ->whereIn('registration_id', DB::table('registrations')->select('id')->where('session_id', $session->id))
            ->orderByDesc('prepared_at')
            ->orderBy('public_id')
            ->get()
            ->map(RegistrationView::document(...))
            ->all();
    }

    /** @return array<string, mixed> */
    private static function event(stdClass $row): array
    {
        return [
            'seq' => $row->seq,
            'actor' => ['type' => $row->actor_type, 'public_id' => $row->actor_public_id],
            'created_at' => $row->created_at,
            'type' => $row->type,
            'data' => (object) array_intersect_key(
                (array) json_decode($row->data, flags: JSON_THROW_ON_ERROR),
                array_flip(self::EVENT_FIELDS[$row->type]),
            ),
        ];
    }

    /**
     * @param array<string, list<mixed>> $rules
     * @return array<string, mixed>
     */
    private static function parameters(Request $request, array $rules): array
    {
        try {
            $query = $request->query();
            if (array_diff_key($query, ['filter' => true, 'page' => true, 'per_page' => true, 'sort' => true]) !== []) {
                DeskInput::invalid('query');
            }

            return Validator::make(
                $query,
                $rules
                + [
                    'page' => ['sometimes', 'integer', 'min:1', 'max:' . intdiv(PHP_INT_MAX, 100)],
                    'per_page' => ['sometimes', 'integer', 'between:1,100'],
                ],
            )->validate();
        } catch (ValidationException $error) {
            if ($request->expectsJson()) {
                throw $error;
            }
            abort(422, __('desk.invalid'));
        }
    }

    /** @return array{string, 'asc'|'desc'} */
    private static function sort(string $sort): array
    {
        return str_starts_with($sort, '-') ? [substr($sort, 1), 'desc'] : [$sort, 'asc'];
    }

    /**
     * @template T of object
     * @param LengthAwarePaginator<int, T> $page
     * @param callable(T): array<string, mixed> $serialize
     * @return array<string, mixed>
     */
    private static function envelope(LengthAwarePaginator $page, callable $serialize): array
    {
        return [
            'items' => array_map($serialize, $page->items()),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}
