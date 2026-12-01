<?php

namespace App\CheckCollect\Data;

use SensitiveParameter;

final readonly class MemberSubmit
{
    private function __construct(
        public int $revision,
        public string $reviewDigest,
        #[SensitiveParameter]
        public string $signatureBytes,
    ) {}

    public static function from(#[SensitiveParameter] mixed $input): self
    {
        $data = Input::object($input, ['expected_revision', 'review_digest', 'signature_png', 'intent']);
        Input::intent($data['intent'], 'intent');

        return new self(
            Input::integer($data['expected_revision'], 'expected_revision'),
            Input::hash($data['review_digest'], 'review_digest'),
            Fingerprint::decodedSignature($data['signature_png']),
        );
    }

    /** @return array{expected_revision: int, review_digest: string, signature_sha256: string, intent: true} */
    public function fingerprint(): array
    {
        return [
            'expected_revision' => $this->revision,
            'review_digest' => $this->reviewDigest,
            'signature_sha256' => hash('sha256', $this->signatureBytes),
            'intent' => true,
        ];
    }
}
