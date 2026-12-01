<?php

namespace App\ServiceDesk;

use App\Models\AgreementDocument;
use App\Support\CanonicalJson;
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
}
