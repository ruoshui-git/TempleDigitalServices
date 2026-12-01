<?php

use App\CheckCollect\Services\ImageContent;
use Tests\TestCase;

uses(TestCase::class);

it('normalizes JPEG orientation from either EXIF byte order and strips the metadata', function (
    string $short,
    string $long,
    string $order,
): void {
    $image = imagecreatetruecolor(1000, 900);
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    $exif =
        "Exif\0\0"
        . $order
        . pack($short, 42)
        . pack($long, 8)
        . pack($short, 1)
        . pack($short, 0x0112)
        . pack($short, 3)
        . pack($long, 1)
        . pack($short, 6)
        . "\0\0"
        . pack($long, 0);
    $rotated = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    $normalized = ImageContent::normalizePhoto($rotated);
    expect($normalized['width'])
        ->toBe(900)
        ->and($normalized['height'])
        ->toBe(1000)
        ->and($normalized['bytes'])
        ->not->toContain("Exif\0\0");
})->with([
    'little endian' => ['v', 'V', 'II'],
    'big endian' => ['n', 'N', 'MM'],
]);
