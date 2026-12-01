<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('tds.demo') !== true || !app()->environment('local')) {
    throw new RuntimeException('Fictional smoke fixture requires a local demo database.');
}
$admin = App\Models\User::query()->where('email', 'admin@cc.example.test')->firstOrFail();
$collector = App\Models\User::query()->where('email', 'collector@cc.example.test')->firstOrFail();
$catalog = new App\CheckCollect\Services\Catalog();
$location = $catalog->location($admin, [
    'name' => '演示批次收款点',
    'active' => true,
    'required' => ['front' => false, 'back' => false],
]);
$purpose = $catalog->purpose($admin, [
    'name_zh' => '演示敬仪',
    'name_en' => 'Sample offering',
    'active' => true,
    'sort' => 0,
]);

$image = imagecreatetruecolor(1600, 900);
imagefill($image, 0, 0, 0xFFFFFF);
$font = config('laravel-pdf.fonts.regular');
imagefttext($image, 38, 0, 80, 150, 0, $font, '虚构支票样张', []);
imagefttext($image, 72, 14, 160, 590, 0, $font, 'SAMPLE · VOID · 演示', []);
imagefttext($image, 28, 0, 120, 800, 0, $font, '000000000  000000000000  000000', []);
ob_start();
imagepng($image);
$bytes = ob_get_clean();
$rows = [];
for ($n = 1; $n <= (int) $argv[1]; $n++) {
    $number = sprintf('%06d', $n);
    $row = new App\CheckCollect\Services\QuickEntry()->quickEntry(
        $collector,
        [
            'location_public_id' => $location['public_id'],
            'values' => [
                'member_name' => '虚构信众' . $number,
                'payer_name' => null,
                'contact' => null,
                'check_number' => $number,
                'check_date' => $n === 1 ? '2026-11-28' : '2026-12-01',
                'amount' => '12.34',
                'purpose' => ['kind' => 'category', 'purpose_category_id' => $purpose['public_id']],
                'notes' => $n === 1 ? '演示备注' : null,
                'staff_notes' => null,
            ],
            'custody' => 'received',
            'verification' => ['verification' => 'verified', 'note' => null],
            'accept' => true,
            'replaces_check_id' => null,
            'override' => null,
            'attestation' => ['intent' => true],
        ],
        $n === 1 ? ['front' => $bytes] : [],
    );
    $rows[] = ['public_id' => $row->public_id, 'revision' => $row->revision];
}

echo json_encode([
    'location' => $location['public_id'],
    'purpose' => $purpose['public_id'],
    'checks' => $rows,
], JSON_THROW_ON_ERROR);
