<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Models\AgreementDocument;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\Workstation;
use App\Support\CanonicalJson;
use App\Support\Idempotency;
use App\Support\IdempotencyOutcome;
use App\Support\IdempotencyReservation;
use App\Support\PdfPageAppender;
use App\Support\PdfPublisher;
use App\Support\PdfRenderer;
use App\Support\Tx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

final readonly class SignAgreement
{
    public function __construct(
        private PdfRenderer $renderer,
        private PdfPageAppender $appender,
        private PdfPublisher $publisher,
    ) {}

    public static function intent(): stdClass
    {
        return (object) [
            'key' => 'sd.registration.sign',
            'zh' => __('guided.intent', locale: 'zh_CN'),
            'en' => __('guided.intent', locale: 'en'),
        ];
    }

    /** @param Closure(): array{Workstation, ServiceSession} $current */
    public function sign(
        Request $request,
        IdempotencyReservation $reservation,
        Closure $current,
        stdClass $input,
        #[SensitiveParameter]
        string $raw,
    ): IdempotencyOutcome {
        try {
            $source = self::source($request, $current, $input);
            if ($source instanceof IdempotencyOutcome) {
                return Idempotency::mutate($reservation, static fn() => $source);
            }
            [$document, $certificate, $language] = $source;
            try {
                $ink = SignaturePng::forCertificate($raw);
            } catch (DeskError $error) {
                return Idempotency::mutate($reservation, static fn() => IdempotencyOutcome::error($error->codeName));
            }
            $evidence = new AgreementSignatureEvidence($document, $certificate, $language, $raw, $ink);
        } catch (Throwable $error) {
            Idempotency::release($reservation);
            throw $error;
        }

        return $this->publisher->publishIdempotent(
            $reservation,
            $document->public_id,
            fn(string $destination) => $this->render($evidence, $destination),
            static fn(string $path, string $hash) => self::commit($current, $input, $evidence, $path, $hash),
        );
    }

    /**
     * @param Closure(): array{Workstation, ServiceSession} $current
     * @return IdempotencyOutcome|array{AgreementDocument, stdClass, string}
     */
    private static function source(Request $request, Closure $current, stdClass $input): IdempotencyOutcome|array
    {
        return Tx::write(static function () use ($current, $input, $request): IdempotencyOutcome|array {
            [$station, $session] = $current();
            $registration = GuidedResponse::eligible($station, $session, $input);
            if ($registration instanceof IdempotencyOutcome) {
                return $registration;
            }

            return [
                GuidedProgress::document($registration),
                self::certificate($request, $station, $session, $registration, $input),
                GuidedProgress::values($registration)->preferred_language,
            ];
        });
    }

    /** @param Closure(): array{Workstation, ServiceSession} $current */
    private static function commit(
        Closure $current,
        stdClass $input,
        AgreementSignatureEvidence $evidence,
        string $path,
        string $hash,
    ): IdempotencyOutcome {
        [$station, $session] = $current();
        $registration = GuidedResponse::eligible($station, $session, $input);
        if ($registration instanceof IdempotencyOutcome) {
            return $registration;
        }

        self::save($station, $session, $evidence, $path, $hash);
        $registration->state = RegistrationState::Signed;
        $response = (object) [
            ...((array) $input),
            'intent' => $evidence->certificate->intent,
            'signed_at' => $evidence->certificate->signed_at,
        ];

        return GuidedResponse::record(
            $station,
            $session,
            $registration,
            $response,
            GuidedProgress::message(ScreenType::Completion, 'signed'),
        );
    }

    private static function certificate(
        Request $request,
        Workstation $station,
        ServiceSession $session,
        Registration $registration,
        stdClass $input,
    ): stdClass {
        $document = GuidedProgress::document($registration);

        return (object) [
            'schema_version' => 1,
            'document_public_id' => $document->public_id,
            'sha256' => $document->reviewed_sha256,
            'document_version' => $document->version,
            'submission_version' => $document->submission_version,
            'registration_public_id' => $registration->public_id,
            'signature_sha256' => $input->signature_sha256,
            'signed_at' => DeskState::now(),
            'workstation_public_id' => $station->public_id,
            'session_public_id' => $session->public_id,
            'generation' => $session->generation,
            'intent' => $session->screen->payload->intent,
            'ua_sha256' => hash('sha256', (string) $request->userAgent()),
        ];
    }

    private function render(AgreementSignatureEvidence $evidence, string $destination): void
    {
        $document = $evidence->document;
        $directory = dirname($destination);
        $reviewed = Storage::disk('local')->path($document->reviewed_pdf_path);
        if (!is_file($reviewed) || hash_file('sha256', $reviewed) !== $document->reviewed_sha256) {
            throw new RuntimeException('Reviewed agreement failed integrity verification.');
        }
        if (
            File::put($directory . '/signature.png', $evidence->raw) !== strlen($evidence->raw)
            || File::put($directory . '/certificate.json', $evidence->json) !== strlen($evidence->json)
        ) {
            throw new RuntimeException('Could not stage signature evidence.');
        }

        $certificatePdf = $directory . '/certificate.pdf';
        $this->renderer->render(
            'pdf.guided.certificate',
            [
                'certificate' => $evidence->certificate,
                'ink' => base64_encode($evidence->ink),
                'language' => $evidence->language,
            ],
            $certificatePdf,
        );
        $this->appender->append($reviewed, $certificatePdf, $destination);
        File::delete($certificatePdf);
    }

    private static function save(
        Workstation $station,
        ServiceSession $session,
        AgreementSignatureEvidence $evidence,
        string $path,
        string $hash,
    ): void {
        $document = $evidence->document;
        $certificate = $evidence->certificate;
        $document->status = AgreementStatus::Signed;
        $document->signed_pdf_path = $path;
        $document->signed_sha256 = $hash;
        $document->certificate = $evidence->json;
        $document->save();
        DB::table('signatures')->insert([
            'document_id' => $document->id,
            'document_sha256' => $document->reviewed_sha256,
            'image_path' => dirname($path) . '/signature.png',
            'image_sha256' => $certificate->signature_sha256,
            'intent' => CanonicalJson::encode($certificate->intent),
            'signed_at' => $certificate->signed_at,
            'workstation_id' => $station->id,
            'session_id' => $session->id,
            'session_generation' => $session->generation,
            'ua_hash' => $certificate->ua_sha256,
        ]);
    }
}
