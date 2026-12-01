<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DeskStaff;
use App\ServiceDesk\AgreementFiles;
use App\ServiceDesk\DeskInput;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\GuidedRegistration;
use App\ServiceDesk\PrepareAgreement;
use App\ServiceDesk\SessionInput;
use App\ServiceDesk\Sessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class GuidedRegistrationController
{
    public function start(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        Sessions::session($actor, $id);
        $input = DeskInput::object(
            DeskJson::read($request),
            ['expected_revision', 'reason', 'previous_registration_id'],
        );
        $input->expected_revision = SessionInput::revision($input);
        $input->reason = SessionInput::reason($input);
        if ($input->previous_registration_id !== null) {
            DeskInput::id($input->previous_registration_id, 'previous_registration_id');
        }

        return response()->json(GuidedRegistration::start($actor, $id, $input), 201);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        GuidedRegistration::find($actor, $id);
        $input = DeskJson::read($request);
        $extra = match ($input->action ?? null) {
            'approve', 'present_document', 'complete' => [],
            'request_correction', 'add_correction_note', 'correct_signed' => ['note'],
            'cancel' => ['cancel_reason'],
            default => DeskInput::invalid('action'),
        };
        self::revisionInput($input, ['action', ...$extra]);
        foreach ($extra as $field) {
            $input->{$field} = DeskInput::text($input->{$field}, $field, 500, multiline: true);
            if (preg_match('/^[\p{Z}\s]*$/u', $input->{$field}) === 1) {
                DeskInput::invalid($field);
            }
        }

        return response()->json(GuidedRegistration::transition($actor, $id, $input));
    }

    public function resume(Request $request, string $id): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        GuidedRegistration::find($actor, $id);
        $input = self::revisionInput(DeskJson::read($request));

        return response()->json(GuidedRegistration::resume($actor, $id, $input));
    }

    public function prepare(Request $request, string $id, PrepareAgreement $agreements): JsonResponse
    {
        $actor = DeskStaff::actor($request);
        GuidedRegistration::find($actor, $id);
        $input = self::revisionInput(DeskJson::read($request), ['submission_version']);
        $input->submission_version = DeskInput::integer($input->submission_version, 'submission_version');

        return response()->json($agreements->prepare($actor, $id, $input, $request->header('Idempotency-Key')), 201);
    }

    public function documents(Request $request, string $id): JsonResponse
    {
        $registration = GuidedRegistration::find(DeskStaff::actor($request), $id);

        return response()->json(AgreementFiles::forRegistration($registration));
    }

    public function file(Request $request, string $id, string $slot): Response
    {
        return AgreementFiles::serve($request, DeskStaff::actor($request), $id, $slot);
    }

    /** @param list<string> $extra */
    private static function revisionInput(stdClass $input, array $extra = []): stdClass
    {
        DeskInput::object($input, ['expected_revision', 'reason', 'expected_registration_revision', ...$extra]);
        $input->expected_revision = SessionInput::revision($input);
        $input->reason = SessionInput::reason($input);
        $input->expected_registration_revision = DeskInput::integer(
            $input->expected_registration_revision,
            'expected_registration_revision',
        );

        return $input;
    }
}
