<?php

namespace App\ServiceDesk;

use App\Enums\AgreementStatus;
use App\Models\AgreementDocument;
use App\Models\ServiceSession;
use App\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use stdClass;

final readonly class AgreementSignatureEvidence
{
    public string $json;

    public function __construct(
        public AgreementDocument $document,
        public stdClass $certificate,
        public string $language,
        #[SensitiveParameter]
        public string $raw,
        #[SensitiveParameter]
        public string $ink,
    ) {
        $this->json = CanonicalJson::encode($certificate);
    }

    public static function record(
        ServiceSession $session,
        AgreementDocument $document,
        stdClass $certificate,
        string $path,
        string $hash,
    ): void {
        $document->status = AgreementStatus::Signed;
        $document->signed_pdf_path = $path;
        $document->signed_sha256 = $hash;
        $document->certificate = CanonicalJson::encode($certificate);
        $document->save();
        DB::table('signatures')->insert([
            'document_id' => $document->id,
            'document_sha256' => $document->reviewed_sha256,
            'image_path' => dirname($path) . '/signature.png',
            'image_sha256' => $certificate->signature_sha256,
            'intent' => CanonicalJson::encode($certificate->intent),
            'signed_at' => $certificate->signed_at,
            'workstation_id' => $session->workstation_id,
            'session_id' => $session->id,
            'session_generation' => $session->generation,
            'ua_hash' => $certificate->ua_sha256,
        ]);
    }
}
