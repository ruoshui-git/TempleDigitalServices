<?php

namespace App\CheckCollect\Data;

use App\CheckCollect\ContractError;
use SensitiveParameter;

final class Fingerprint
{
    public static function decodedSignature(#[SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 699_052) {
            ContractError::Signature->fail();
        }
        $bytes = base64_decode($value, true);
        if (
            $bytes === false
            || $bytes === ''
            || strlen($bytes) > 524_288
            || !hash_equals(base64_encode($bytes), $value)
        ) {
            ContractError::Signature->fail();
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<array{field: string, bytes: string}> $parts
     * @return array{fields: object, files: list<array{field: string, sha256: string, size: int}>}
     */
    public static function multipart(array $fields, #[SensitiveParameter] array $parts): array
    {
        $files = array_map(static fn(array $part) => [
            'field' => $part['field'],
            'sha256' => hash('sha256', $part['bytes']),
            'size' => strlen($part['bytes']),
        ], $parts);
        usort(
            $files,
            static fn(array $a, array $b) => (
                strcmp($a['field'], $b['field']) ?: strcmp($a['sha256'], $b['sha256']) ?: $a['size'] <=> $b['size']
            ),
        );

        return ['fields' => (object) $fields, 'files' => $files];
    }
}
