<?php

namespace App\Http\Controllers;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Services\FileAccess;
use App\CheckCollect\Services\MemberWorkflow;
use App\Enums\PhotoSide;
use App\Http\Member\MemberHttp;
use App\Http\Member\MemberPhotoResponse;
use App\Http\Middleware\MemberRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final readonly class MemberDraftController
{
    public function __construct(
        private MemberWorkflow $workflow,
    ) {}

    public function start(Request $request, string $slug): JsonResponse
    {
        MemberHttp::emptyBody($request);
        $result = $this->workflow->start($slug, MemberRequest::locale($request));

        return MemberHttp::draftResponse(
            $result['draft'],
            $result['credential']->expiresAt,
            201,
        )->withCookie(MemberHttp::cookie($request, $result['credential']));
    }

    public function replacement(Request $request, string $id): JsonResponse
    {
        $token = MemberHttp::token($request);
        MemberHttp::emptyBody($request);
        $result = $this->workflow->startReplacement($token, $id, MemberRequest::locale($request));

        return MemberHttp::draftResponse(
            $result['draft'],
            $result['credential']->expiresAt,
            201,
        )->withCookie(MemberHttp::cookie($request, $result['credential']));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $result = $this->workflow->draft(MemberHttp::token($request), $id, MemberRequest::locale($request));

        return MemberHttp::draftResponse($result['draft'], $result['expires_at']);
    }

    public function edit(Request $request, string $id): JsonResponse
    {
        $token = MemberHttp::token($request);
        $locale = MemberRequest::locale($request);
        MemberWorkflow::editing($token, $id, $locale);
        $data = (array) MemberHttp::json($request);
        $revision = Input::integer($data['expected_revision'] ?? null, 'expected_revision');
        unset($data['expected_revision']);

        return response()->json($this->workflow->edit($token, $id, $locale, $revision, $data));
    }

    public function upload(Request $request, string $id, string $side): JsonResponse
    {
        $token = MemberHttp::token($request);
        $locale = MemberRequest::locale($request);
        MemberWorkflow::editing($token, $id, $locale);
        $slot = PhotoSide::tryFrom($side) ?? ContractError::Scope->fail();
        $revision = self::uploadRevision($request);
        $file = $request->file('image');
        if (!$file instanceof UploadedFile) {
            Input::invalid('image');
        }
        if (
            in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            || $file->getSize() > (8 * 1_048_576)
        ) {
            ContractError::ImageSize->fail();
        }
        if (!$file->isValid()) {
            ContractError::ImageFormat->fail();
        }

        return response()->json(
            $this->workflow->photo($token, $id, $locale, $revision, $slot, $file->getContent()),
            201,
        );
    }

    private static function uploadRevision(Request $request): int
    {
        Input::object($request->request->all(), ['expected_revision']);
        Input::object($request->files->all(), ['image']);
        $revision = $request->request->all()['expected_revision'];
        if (!is_string($revision) || preg_match('/\A[1-9][0-9]{0,15}\z/', $revision) !== 1) {
            Input::invalid('expected_revision');
        }

        return Input::integer((int) $revision, 'expected_revision');
    }

    public function photo(Request $request, string $id, string $side): Response
    {
        $token = MemberHttp::token($request);
        $locale = MemberRequest::locale($request);
        $slot = PhotoSide::tryFrom($side);
        if ($slot === null) {
            MemberWorkflow::editing($token, $id, $locale);
            ContractError::Scope->fail();
        }
        $file = new FileAccess()->memberPhoto($token, $id, $slot, $locale);

        return MemberPhotoResponse::make($request, $file);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $token = MemberHttp::token($request);
        $locale = MemberRequest::locale($request);
        MemberWorkflow::editing($token, $id, $locale);
        $data = Input::object(MemberHttp::json($request), ['expected_revision']);
        $revision = Input::integer($data['expected_revision'], 'expected_revision');

        return response()->json($this->workflow->review($token, $id, $locale, $revision));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $keys = $request->headers->all('Idempotency-Key');
        $result = $this->workflow->submit(
            MemberHttp::token($request),
            $id,
            MemberRequest::locale($request),
            count($keys) === 1 ? $keys[0] : null,
            $request->getContent(),
        );

        return response()->json($result['receipt'])->withCookie(MemberHttp::cookie($request, $result['credential']));
    }
}
