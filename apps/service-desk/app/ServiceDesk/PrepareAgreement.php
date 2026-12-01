<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Support\Idempotency;
use App\Support\IdempotencyAccess;
use App\Support\IdempotencyOutcome;
use App\Support\IdempotencyReservation;
use App\Support\PdfPublisher;
use App\Support\PdfRenderer;
use App\Support\Tx;
use Illuminate\Support\Str;
use LogicException;
use setasign\Fpdi\Fpdi;
use stdClass;
use Throwable;

final readonly class PrepareAgreement
{
    public function __construct(
        private PdfRenderer $renderer,
        private PdfPublisher $publisher,
    ) {}

    /** @return array<string, mixed> */
    public function prepare(User $actor, string $id, stdClass $input, ?string $key): array
    {
        $authorize = static function () use ($actor, $id, $input): IdempotencyAccess {
            $registration = GuidedRegistration::find($actor, $id);
            $session = GuidedRegistration::session($actor, $registration);
            Sessions::authorizeActive($actor, $session, $input->reason, $session->revision);

            return IdempotencyAccess::Write;
        };
        $reservation = Idempotency::reserve(
            [
                'principal_type' => 'staff',
                'principal_id' => strtoupper($actor->public_id),
                'action' => 'registration.prepare_document',
                'resource_public_id' => $id,
            ],
            $key,
            $input,
            $authorize,
        );

        $outcome = $reservation->outcome;
        if ($outcome === null) {
            try {
                $data = Tx::write(static fn() => self::eligible($actor, $id, $input, GuidedProgress::values(...)));
            } catch (Throwable $error) {
                Idempotency::release($reservation);
                throw $error;
            }
            if ($data instanceof IdempotencyOutcome) {
                $outcome = Idempotency::mutate($reservation, static fn() => $data);
            } else {
                $outcome = $this->publish($actor, $id, $input, $reservation, $data);
            }
        }

        return Tx::write(static function () use ($authorize, $actor, $id, $outcome): array {
            $authorize();
            $registration = GuidedRegistration::find($actor, $id);
            $state = DeskState::staff(GuidedRegistration::session($actor, $registration));
            if ($outcome->errorCode !== null) {
                throw new DeskError($outcome->errorCode, $state);
            }
            if (
                $outcome->resultType !== 'agreement_document'
                || !AgreementDocument::query()->where('registration_id', $registration->id)->where(
                    'public_id',
                    $outcome->reference->document_public_id ?? null,
                )->exists()
            ) {
                throw new LogicException('Invalid prepared agreement reference.');
            }

            return $state;
        });
    }

    private function publish(
        User $actor,
        string $id,
        stdClass $input,
        IdempotencyReservation $reservation,
        stdClass $data,
    ): IdempotencyOutcome {
        $documentId = strtoupper((string) Str::ulid());
        $preparedAt = DeskState::now();
        $pages = 0;

        return $this->publisher->publishIdempotent(
            $reservation,
            $documentId,
            function (string $destination) use ($data, $id, $input, $preparedAt, &$pages): void {
                $this->renderer->render(
                    'pdf.guided.agreement',
                    [
                        'values' => $data,
                        'language' => $data->preferred_language,
                        'registrationId' => $id,
                        'submissionVersion' => $input->submission_version,
                        'preparedAt' => $preparedAt,
                    ],
                    $destination,
                );
                $pages = new Fpdi()->setSourceFile($destination);
            },
            static function (string $path, string $hash) use (
                $actor,
                $id,
                $input,
                $documentId,
                $preparedAt,
                &$pages,
            ): IdempotencyOutcome {
                return self::eligible($actor, $id, $input, static function (
                    Registration $registration,
                    ServiceSession $session,
                ) use ($actor, $path, $hash, $documentId, $preparedAt, $pages, $input): IdempotencyOutcome {
                    $document = new AgreementDocument();
                    $document->public_id = $documentId;
                    $document->registration_id = $registration->id;
                    $document->version =
                        (int) AgreementDocument::query()->where('registration_id', $registration->id)->max('version')
                        + 1;
                    $document->submission_version = $input->submission_version;
                    $document->status = AgreementStatus::Prepared;
                    $document->reviewed_pdf_path = $path;
                    $document->reviewed_sha256 = $hash;
                    $document->reviewed_pages = $pages;
                    $document->prepared_at = $preparedAt;
                    $document->save();

                    $registration->current_document_version = $document->version;
                    $registration->state = RegistrationState::AgreementPrepared;
                    GuidedProgress::finish(
                        $actor,
                        $session,
                        $registration,
                        GuidedProgress::message(ScreenType::Waiting, 'wait_for_staff'),
                    );

                    return IdempotencyOutcome::success(
                        201,
                        'agreement_document',
                        (object) ['document_public_id' => $documentId],
                    );
                });
            },
        );
    }

    /**
     * @template T
     * @param \Closure(Registration, ServiceSession): T $action
     * @return T|IdempotencyOutcome
     */
    private static function eligible(User $actor, string $id, stdClass $input, \Closure $action): mixed
    {
        $registration = GuidedRegistration::find($actor, $id);
        $session = GuidedRegistration::session($actor, $registration);
        try {
            GuidedRegistration::authorize($actor, $session, $registration, $input);
        } catch (DeskError $error) {
            if ($error->codeName === 'E-STALE-REVISION') {
                return IdempotencyOutcome::error($error->codeName);
            }
            throw $error;
        }
        if (
            $registration->state !== RegistrationState::Confirmed
            || $registration->paused
            || $registration->current_submission_version !== $input->submission_version
        ) {
            throw new DeskError('E-TRANSITION', DeskState::staff($session));
        }

        return $action($registration, $session);
    }
}
