<?php

use App\CheckCollect\ContractError;
use App\CheckCollect\ContractViolation;
use App\CheckCollect\Services\ImageContent;
use Tests\TestCase;

uses(TestCase::class);

it('rejects visually blank signature ink on white', function (int $channel, int $alpha): void {
    expect(fn() => ImageContent::signature(signature_with_ink($channel, $alpha)))
        ->toThrow(static fn(ContractViolation $error) => expect($error->error)->toBe(ContractError::Signature));
})->with([
    'fully transparent black' => [0, 127],
    'nearly transparent black' => [0, 126],
    'opaque white' => [255, 0],
    'opaque near white' => [254, 0],
]);

it('accepts visible translucent signature ink on white', function (): void {
    expect(fn() => ImageContent::signature(signature_with_ink(32, 64)))->not->toThrow(Throwable::class);
});

function signature_with_ink(int $channel, int $alpha): string
{
    $image = imagecreatetruecolor(24, 24);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imageline($image, 1, 2, 22, 9, imagecolorallocatealpha($image, $channel, $channel, $channel, $alpha));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}
