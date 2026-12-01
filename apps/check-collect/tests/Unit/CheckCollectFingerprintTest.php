<?php

use App\CheckCollect\Data\CheckFormat;
use App\CheckCollect\Data\Fingerprint;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\JsonInput;
use App\Support\CanonicalJson;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

it('reproduces the three canonical JSON vectors', function (string $input, string $expected, string $hash): void {
    $bytes = CanonicalJson::encode(JsonInput::parse($input));
    expect($bytes)->toBe($expected)->and(hash('sha256', $bytes))->toBe($hash);
})->with([
    [
        '{"purpose":"捐款","amount_cents":12345,"check_number":"000073"}',
        '{"amount_cents":12345,"check_number":"000073","purpose":"捐款"}',
        'e75c4eb597332ffbfb154c053efeb0449240653f8e288b998738fda8c9036809',
    ],
    [
        '{"z":[3,{"b":true,"a":null}],"a":{},"m":[]}',
        '{"a":{},"m":[],"z":[3,{"a":null,"b":true}]}',
        '871f26405ca4f27f481e9a064019d69c5d82668d268144dcfb5c04168549d95f',
    ],
    [
        '{"中文":"演示\n签名/证据","A":-1,"a":0}',
        '{"A":-1,"a":0,"中文":"演示\n签名/证据"}',
        '8456e9f2dbdc396571087088b74bcd7ad736967afd785d1dc1b794c1bcf0be23',
    ],
]);

it('rejects invalid or ambiguous canonical JSON input', function (string $raw): void {
    expect(static fn() => JsonInput::parse($raw))->toThrow(ValidationException::class);
})->with(['{"x":0,"x":1}', '[{"x":0,"\u0078":1}]', '1.0', '9007199254740992', '"\ud800"', "\"\xff\""]);

it('preserves numeric object keys and their code point order', function (): void {
    expect(CanonicalJson::encode(JsonInput::parse('{"2":9,"10":-0,"0":[{},[]]}')))->toBe('{"0":[{},[]],"10":0,"2":9}');
    expect(CanonicalJson::encode(JsonInput::parse('{"z":1,"\u0000key":2}')))->toBe('{"\u0000key":2,"z":1}');
});

it('reproduces the decoded signature and repeated multipart fixtures', function (): void {
    $fixture = 'fictional fingerprint bytes';
    $bytes = Fingerprint::decodedSignature(base64_encode($fixture));
    $signature = CanonicalJson::encode(['signature_sha256' => hash('sha256', $bytes), 'intent' => true]);
    expect(hash('sha256', $signature))->toBe('3e070a6234622ddc6b01f5346ac8fbb080a8c3be02c1bfde008756473077cf2b');
    $front = ['field' => 'front', 'bytes' => $fixture];
    $parts = Fingerprint::multipart(['expected_revision' => 1], [$front, [...$front, 'field' => 'back'], $front]);
    expect($parts['files'])
        ->toHaveCount(3)
        ->and(hash('sha256', CanonicalJson::encode($parts)))
        ->toBe('155809a7ed4a86154edf939268e6899a79967f3b24b808796e8c351a3527012b');
});

it('enforces decimal amount bounds and natural sort with leading zeroes', function (): void {
    expect(CheckFormat::cents(' 999999.99 '))
        ->toBe(99_999_999)
        ->and(CheckFormat::cents('1000000.00'))
        ->toBe(100_000_000)
        ->and(strcmp(CheckFormat::numberSort('000'), CheckFormat::numberSort('2')))
        ->toBeLessThan(0)
        ->and(strcmp(CheckFormat::numberSort('2'), CheckFormat::numberSort('000010')))
        ->toBeLessThan(0);
    expect(static fn() => CheckFormat::cents('1000000.01'))
        ->toThrow(ValidationException::class)
        ->and(static fn() => CheckFormat::checkNumber('３'))
        ->toThrow(ValidationException::class)
        ->and(static fn() => CheckFormat::checkDate('2026-02-29'))
        ->toThrow(ValidationException::class);
});
