<?php

namespace Database\Seeders;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use App\ServiceDesk\AgreementSignatureEvidence;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\GuidedProgress;
use App\ServiceDesk\GuidedRegistrationActions;
use App\ServiceDesk\GuidedResponse;
use App\ServiceDesk\RegistrationInput;
use App\ServiceDesk\SessionRecords;
use App\Support\Tx;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;

final class ServiceDeskDemoHistory
{
    private const string COMPLETED = '01K00DE0000000000000000004';
    private const string CANCELLED = '01K00DE0000000000000000005';

    public static function seed(User $employee, Workstation $station): void
    {
        if (!self::canSeed($station)) {
            return;
        }

        $values = RegistrationInput::registration(
            (object) [
                'name' => 'Sample Visitor',
                'phone' => '202-555-0116',
                'email' => null,
                'address' => null,
                'preferred_language' => 'en',
                'emergency_contact' => null,
                'consent_registration' => true,
                'consent_contact' => false,
            ],
            draft: false,
        );
        $certificate = (object) [
            'schema_version' => 1,
            'document_public_id' => strtoupper((string) Str::ulid()),
            'document_version' => 1,
            'submission_version' => 1,
            'registration_public_id' => strtoupper((string) Str::ulid()),
            'signed_at' => DeskState::now(),
            'workstation_public_id' => $station->public_id,
            'session_public_id' => self::COMPLETED,
            'generation' => $station->session_generation + 1,
            'ua_sha256' => hash('sha256', 'Service Desk fictional seed'),
        ];

        $directory = ServiceDeskDemoFiles::directory($certificate->document_public_id);
        $recorded = false;
        try {
            [$reviewed, $signed, $certificate] = ServiceDeskDemoFiles::agreements($directory, $certificate, $values);
            $recorded = Tx::write(static function () use (
                $employee,
                $station,
                $values,
                $reviewed,
                $signed,
                $certificate,
            ): bool {
                $current = Workstation::query()->findOrFail($station->id);
                if ($current->session_generation !== $station->session_generation || !self::canSeed($current)) {
                    return false;
                }

                Date::withTestNow($certificate->signed_at . ' UTC', static function () use (
                    $employee,
                    $current,
                    $values,
                    $reviewed,
                    $signed,
                    $certificate,
                ): void {
                    self::complete($employee, $current, $values, [$reviewed, $signed], $certificate);
                    self::cancel($employee, $current);
                });

                return true;
            });
        } finally {
            if (!$recorded) {
                File::deleteDirectory(Storage::disk('local')->path(dirname($directory)));
            }
        }
    }

    private static function canSeed(Workstation $station): bool
    {
        return (
            $station->active_session_id === null
            && !ServiceSession::query()->whereIn('public_id', [self::COMPLETED, self::CANCELLED])->exists()
        );
    }

    /** @param array{string, string} $files */
    private static function complete(
        User $employee,
        Workstation $station,
        stdClass $values,
        array $files,
        stdClass $certificate,
    ): void {
        [$reviewed, $signed] = $files;
        $session = SessionRecords::open($employee, $station, self::COMPLETED);
        $registration = self::registration($employee, $session, $certificate->registration_public_id);
        self::respond($station, $session, $registration, 'submit_registration', ['values' => $values]);
        GuidedProgress::finish($employee, $session, $registration, GuidedRegistrationActions::approve($registration));
        self::respond($station, $session, $registration, 'confirm');

        $document = new AgreementDocument();
        $document->public_id = $certificate->document_public_id;
        $document->registration_id = $registration->id;
        $document->version = $certificate->document_version;
        $document->submission_version = $certificate->submission_version;
        $document->status = AgreementStatus::Prepared;
        $document->reviewed_pdf_path = $reviewed;
        $document->reviewed_sha256 = $certificate->sha256;
        $document->reviewed_pages = 1;
        $document->prepared_at = $certificate->signed_at;
        $document->save();

        $registration->current_document_version = $document->version;
        $registration->state = RegistrationState::AgreementPrepared;
        GuidedProgress::finish(
            $employee,
            $session,
            $registration,
            GuidedProgress::message(ScreenType::Waiting, 'wait_for_staff'),
        );
        GuidedProgress::finish(
            $employee,
            $session,
            $registration,
            GuidedRegistrationActions::presentDocument($registration),
        );
        $reference = ['document_public_id' => $document->public_id, 'sha256' => $document->reviewed_sha256];
        self::respond($station, $session, $registration, 'acknowledge_review', $reference + ['last_page' => 1]);

        AgreementSignatureEvidence::record(
            $session,
            $document,
            $certificate,
            $signed,
            pathinfo($signed, PATHINFO_FILENAME),
        );
        $registration->state = RegistrationState::Signed;
        GuidedResponse::record(
            $station,
            $session,
            $registration,
            self::response(
                $session,
                'sign',
                $reference
                + [
                    'intent' => $certificate->intent,
                    'signature_sha256' => $certificate->signature_sha256,
                    'signed_at' => $certificate->signed_at,
                ],
            ),
            GuidedProgress::message(ScreenType::Completion, 'signed'),
        );
        GuidedProgress::finish($employee, $session, $registration, GuidedRegistrationActions::complete($registration));
        self::close($employee, $station, $session, null);
    }

    private static function cancel(User $employee, Workstation $station): void
    {
        $session = SessionRecords::open($employee, $station, self::CANCELLED);
        $registration = self::registration($employee, $session, strtoupper((string) Str::ulid()));
        $reason = __('desk.demo_cancel_reason');
        GuidedProgress::finish(
            $employee,
            $session,
            $registration,
            GuidedRegistrationActions::cancel($registration, $reason),
        );
        self::close($employee, $station, $session, $reason);
    }

    private static function registration(User $employee, ServiceSession $session, string $id): Registration
    {
        $registration = new Registration();
        $registration->public_id = $id;
        $registration->session_id = $session->id;
        $registration->state = RegistrationState::Collecting;
        $registration->revision = 0;
        $registration->paused = false;
        $registration->created_at = $session->started_at;
        GuidedProgress::finish($employee, $session, $registration, GuidedProgress::info($registration));

        return $registration;
    }

    /** @param array<string, mixed> $fields */
    private static function respond(
        Workstation $station,
        ServiceSession $session,
        Registration $registration,
        string $action,
        array $fields = [],
    ): void {
        $response = self::response($session, $action, $fields);
        GuidedResponse::record(
            $station,
            $session,
            $registration,
            $response,
            GuidedResponse::apply($registration, $response),
        );
    }

    /** @param array<string, mixed> $fields */
    private static function response(ServiceSession $session, string $action, array $fields): stdClass
    {
        return (object) [
            'action' => $action,
            'origin' => 'guided',
            'type' => $session->screen->type,
            'expected_revision' => $session->revision,
            ...$fields,
        ];
    }

    private static function close(User $employee, Workstation $station, ServiceSession $session, ?string $reason): void
    {
        SessionRecords::close($employee, $session, $reason, null);
        SessionRecords::advance($station, null);
    }
}
