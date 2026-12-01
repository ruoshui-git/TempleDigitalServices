<?php

namespace App\Http\Controllers;

use App\CheckCollect\Data\AmendmentInput;
use App\CheckCollect\Data\BatchInput;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\HandoverInput;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Reports\BatchPageOptions;
use App\CheckCollect\Reports\BatchPages;
use App\CheckCollect\Reports\BatchRequest;
use App\CheckCollect\Reports\ReportDocument;
use App\CheckCollect\Services\BatchPublication;
use App\CheckCollect\Services\BatchTransitions;
use App\CheckCollect\Services\ReportRecords;
use App\Enums\BatchStatus;
use App\Enums\StaffRole;
use App\Models\Batch;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

// One endpoint per frozen batch action.
// @mago-expect lint:too-many-methods
final readonly class BatchController
{
    public function __construct(
        private BatchTransitions $transitions,
        private BatchPublication $publication,
        private ReportDocument $document,
    ) {}

    public function index(Request $request): Response
    {
        CheckCollectPolicy::collector($request->user());
        Inertia::share('batchLocations', BatchPageOptions::locations());

        return Inertia::render('Batches/Index', BatchPages::listing($request->query()));
    }

    public function show(Request $request, string $id): Response
    {
        return Tx::read(static function () use ($request, $id): Response {
            $batch = CheckCollectPolicy::batch($request->user(), BatchRequest::id($id));
            $actor = CheckCollectPolicy::collector($request->user());
            if ($request->query() !== []) {
                Input::invalid('query');
            }
            $amend = $batch->status === BatchStatus::Submitted && $actor->role === StaffRole::Admin;
            Inertia::share('batchControls', BatchPageOptions::controls($batch, $amend));
            Inertia::share('batchHandoverNames', BatchPageOptions::handoverNames($batch));
            if ($batch->status === BatchStatus::Submitted) {
                Inertia::share('batchPublication', BatchView::report($batch, ReportRecords::latest($batch), $actor));
            }

            return Inertia::render('Batches/Show', BatchView::detail($batch, $actor));
        });
    }

    public function store(Request $request): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        $actor = CheckCollectPolicy::collector($request->user());
        $input = BatchInput::from(BatchRequest::json($request));

        return self::detail($this->transitions->create($actor, $input), $actor, 201);
    }

    public function edit(Request $request, string $id): JsonResponse
    {
        [$actor, $body, $revision] = self::expected($request, $id, ['title', 'report_heading', 'notes']);
        $input = BatchInput::from($body, create: false);

        return self::detail($this->transitions->edit($actor, $id, $revision, $input), $actor);
    }

    public function add(Request $request, string $id): JsonResponse
    {
        [$actor, $body, $revision] = self::expected($request, $id, ['check_public_id', 'expected_check_revision']);
        $batch = $this->transitions->add(
            $actor,
            $id,
            $revision,
            Input::id($body['check_public_id'], 'check_public_id'),
            Input::integer($body['expected_check_revision'], 'expected_check_revision'),
        );

        return self::detail($batch, $actor);
    }

    public function remove(Request $request, string $id, string $checkId): JsonResponse
    {
        [$actor, $body, $revision] = self::expected($request, $id, ['expected_check_revision']);
        $batch = $this->transitions->remove(
            $actor,
            $id,
            $revision,
            BatchRequest::id($checkId),
            Input::integer($body['expected_check_revision'], 'expected_check_revision'),
        );

        return self::detail($batch, $actor);
    }

    public function move(Request $request, string $id, string $checkId): JsonResponse
    {
        [$actor, $body, $revision] = self::expected(
            $request,
            $id,
            [
                'expected_check_revision',
                'destination_public_id',
                'expected_destination_revision',
            ],
        );
        $moved = $this->transitions->move(
            $actor,
            $id,
            $revision,
            BatchRequest::id($checkId),
            Input::integer($body['expected_check_revision'], 'expected_check_revision'),
            Input::id($body['destination_public_id'], 'destination_public_id'),
            Input::integer($body['expected_destination_revision'], 'expected_destination_revision'),
        );

        return self::json(Tx::read(static fn() => [
            'source' => BatchView::detail($moved['source']->refresh(), $actor),
            'destination' => BatchView::detail($moved['destination']->refresh(), $actor),
        ]));
    }

    public function prepare(Request $request, string $id): JsonResponse
    {
        [$actor, , $revision] = self::expected($request, $id);

        return self::json($this->publication->prepare(
            $actor,
            $id,
            $revision,
            $request->header('Idempotency-Key'),
            $this->document->render(...),
        ));
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        [$actor, $body, $revision] = self::expected($request, $id, ['reason']);
        $reason = Input::text($body['reason'], 'reason', 500);

        return self::detail($this->transitions->reopen($actor, $id, $revision, $reason), $actor);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $actor = self::collector($request, $id);
        $input = HandoverInput::from(BatchRequest::json($request), initial: true);

        return self::json($this->publication->submit($actor, $id, $input, $request->header('Idempotency-Key')));
    }

    public function amend(Request $request, string $id): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        CheckCollectPolicy::amendment($request->user(), BatchRequest::id($id));
        $actor = CheckCollectPolicy::admin($request->user());
        $input = AmendmentInput::from(BatchRequest::json($request));

        return self::json(
            $this->publication->amend(
                $actor,
                $id,
                $input,
                $request->header('Idempotency-Key'),
                $this->document->render(...),
            ),
            201,
        );
    }

    public function handover(Request $request, string $id, string $revision): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        $actor = CheckCollectPolicy::staff($request->user());
        CheckCollectPolicy::handover($actor, BatchRequest::id($id));
        $number = BatchRequest::revision($revision);
        CheckCollectPolicy::report($actor, $id, $number);
        $input = HandoverInput::from(BatchRequest::json($request));

        return self::json(
            $this->publication->handover($actor, $id, $number, $input, $request->header('Idempotency-Key')),
            201,
        );
    }

    private static function collector(Request $request, string $id): User
    {
        $request->headers->set('Accept', 'application/json');
        CheckCollectPolicy::batch($request->user(), BatchRequest::id($id));

        return CheckCollectPolicy::collector($request->user());
    }

    /**
     * @param list<string> $keys
     * @return array{User, array<string, mixed>, int}
     */
    private static function expected(Request $request, string $id, array $keys = []): array
    {
        $actor = self::collector($request, $id);
        $body = Input::object(BatchRequest::json($request), ['expected_revision', ...$keys]);
        $revision = Input::integer($body['expected_revision'], 'expected_revision');
        unset($body['expected_revision']);

        return [$actor, $body, $revision];
    }

    private static function detail(Batch $batch, User $actor, int $status = 200): JsonResponse
    {
        return self::json(Tx::read(static fn() => BatchView::detail($batch->refresh(), $actor)), $status);
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
    }
}
