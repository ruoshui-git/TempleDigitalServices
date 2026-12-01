<?php

namespace App\Http\Controllers\Collector;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\JsonInput;
use App\CheckCollect\Services\CheckCorrections;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\MemberWorkflow;
use App\CheckCollect\Services\QuickEntry;
use App\Enums\GrantKind;
use App\Enums\PhotoSide;
use App\Http\Member\MemberOrigin;
use App\Models\Check;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

// Route entry points validate input before invoking the phase A domain services.
// @mago-expect lint:too-many-methods
final class CheckWriteController
{
    public function __construct(
        private readonly CheckTransitions $transitions,
        private readonly CheckCorrections $corrections,
    ) {}

    public function store(Request $request, QuickEntry $entry): JsonResponse
    {
        $staff = CheckCollectPolicy::collector($request->user());
        $type = self::media($request, ['application/json', 'multipart/form-data']);
        if ($type === 'application/json') {
            return self::detail($entry->quickEntry($staff, JsonInput::parse($request->getContent())), 201);
        }

        self::uploadLimit($request, 17);
        $form = Input::object($request->request->all(), ['data']);
        $files = Input::object($request->allFiles(), [], ['front', 'back']);
        $photos = [];
        foreach ($files as $side => $file) {
            $photos[$side] = self::image($file, $side);
        }
        $data = JsonInput::parse(Input::text($form['data'], 'data', 1_048_576, multiline: true));

        return self::detail($entry->quickEntry($staff, $data, $photos), 201);
    }

    public function purpose(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['purpose', 'reason']);

        return self::detail($this->corrections->editPurpose($staff, $id, $revision, $data['purpose'], $data['reason']));
    }

    public function notes(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['contact', 'notes', 'staff_notes']);

        return self::detail($this->transitions->editNotes($staff, $id, $revision, $data));
    }

    public function custody(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['action']);
        if ($data['action'] !== 'receive') {
            Input::invalid('action');
        }

        return self::detail($this->transitions->receive($staff, $id, $revision));
    }

    public function verification(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['verification', 'note']);

        return self::detail($this->transitions->verify($staff, $id, $revision, $data));
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['action'], ['reason', 'fields']);

        return self::detail($this->transitions->transition($staff, $id, $revision, $data));
    }

    public function versions(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['action'], ['changes', 'attestation']);
        $check = match ($data['action']) {
            'stage' => $this->corrections->stage(
                $staff,
                $id,
                $revision,
                Input::object($data, ['action', 'changes'])['changes'],
            ),
            'promote' => $this->corrections->promote(
                $staff,
                $id,
                $revision,
                Input::object($data, ['action', 'attestation'])['attestation'],
            ),
            default => Input::invalid('action'),
        };

        return self::detail($check);
    }

    public function duplicate(Request $request, string $id): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['reason']);

        return self::detail($this->transitions->dismissDuplicate($staff, $id, $revision, $data['reason']));
    }

    /**
     * @param list<string> $keys
     * @param list<string> $optional
     * @return array{User, string, int, array<string, mixed>}
     */
    private static function mutation(Request $request, string $id, array $keys, array $optional = []): array
    {
        $staff = CheckCollectPolicy::collector($request->user());
        $id = CheckRequest::authorizedId($request, $id);
        self::media($request, ['application/json']);
        $data = Input::object(JsonInput::parse($request->getContent()), ['expected_revision', ...$keys], $optional);
        $revision = Input::integer($data['expected_revision'], 'expected_revision');
        unset($data['expected_revision']);

        return [$staff, $id, $revision, $data];
    }

    public function photo(Request $request, string $id, string $side): JsonResponse
    {
        $staff = CheckCollectPolicy::collector($request->user());
        $id = CheckRequest::authorizedId($request, $id);
        $side = PhotoSide::tryFrom($side) ?? ContractError::Scope->fail();
        self::media($request, ['multipart/form-data']);
        self::uploadLimit($request, 9);
        $form = Input::object($request->request->all(), ['expected_revision'], ['reason']);
        $files = Input::object($request->allFiles(), ['image']);
        $revision = CheckRequest::decimal($form['expected_revision'], 'expected_revision');

        return self::detail($this->corrections->photo(
            $staff,
            $id,
            $revision,
            $side,
            self::image($files['image'], 'image'),
            $form['reason'] ?? null,
        ));
    }

    public function grant(Request $request, string $id, MemberWorkflow $workflow): JsonResponse
    {
        [$staff, $id, $revision, $data] = self::mutation($request, $id, ['kind', 'reason']);
        $kind = match ($data['kind']) {
            'correction' => GrantKind::Correction,
            'replacement' => GrantKind::Replacement,
            default => Input::invalid('kind'),
        };
        $origin = MemberOrigin::forLink();
        $link = $workflow->issue($staff, $id, $revision, $kind, $data['reason']);
        $link['url'] = $origin . $link['url'];
        // The JSON body is the frozen GrantLink. Keep its one-time QR on the same private response.
        $qr = new Writer(new GDLibRenderer(180, 4));

        return CheckController::json($link, 201)->header(
            'X-TDS-Grant-QR',
            base64_encode($qr->writeString($link['url'])),
        );
    }

    private static function detail(Check $check, int $status = 200): JsonResponse
    {
        return CheckController::json(Tx::read(static fn() => CheckView::detail($check->refresh())), $status);
    }

    /** @param list<string> $accepted */
    private static function media(Request $request, array $accepted): string
    {
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
        if (!in_array($type, $accepted, true)) {
            throw new HttpResponseException(response()->json(
                [
                    'error' => ['code' => 'E-MEDIA', 'message' => __('collector.media')],
                ],
                415,
                ['Cache-Control' => 'private, no-store'],
            ));
        }

        return $type;
    }

    private static function uploadLimit(Request $request, int $mib): void
    {
        if ((int) $request->server('CONTENT_LENGTH') > ($mib * 1_048_576)) {
            ContractError::ImageSize->fail();
        }
    }

    private static function image(mixed $file, string $field): string
    {
        if (!$file instanceof UploadedFile) {
            Input::invalid($field);
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            ContractError::ImageSize->fail();
        }
        if (!$file->isValid()) {
            Input::invalid($field);
        }
        if ($file->getSize() > (8 * 1_048_576)) {
            ContractError::ImageSize->fail();
        }

        return $file->getContent();
    }
}
