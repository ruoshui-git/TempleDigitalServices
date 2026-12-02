<?php

use App\CheckCollect\Fixtures\CheckPhotoFixtures;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('tds.demo') !== true || !app()->environment('local')) {
    throw new RuntimeException('Fictional smoke fixture requires a local demo database.');
}
$admin = App\Models\User::query()->where('email', 'admin@cc.example.test')->firstOrFail();
$collector = App\Models\User::query()->where('email', 'collector@cc.example.test')->firstOrFail();
$catalog = new App\CheckCollect\Services\Catalog();
$membership = ($argv[2] ?? null) === 'membership';
$location = $catalog->location($admin, [
    'name' => $membership ? '演示重复号码收款点' : '演示批次收款点',
    'active' => true,
    'required' => ['front' => false, 'back' => false],
]);
$purpose = $catalog->purpose($admin, [
    'name_zh' => $membership ? '演示批次用途' : '演示敬仪',
    'name_en' => $membership ? 'Sample batch purpose' : 'Sample offering',
    'active' => true,
    'sort' => 0,
]);

$bytes = CheckPhotoFixtures::front((string) config('laravel-pdf.fonts.regular'));
$rows = [];
for ($n = 1; $n <= (int) $argv[1]; $n++) {
    $number = sprintf('%06d', $n);
    $row = new App\CheckCollect\Services\QuickEntry()->quickEntry(
        $collector,
        [
            'location_public_id' => $location['public_id'],
            'values' => [
                'member_name' => '虚构信众' . ($membership ? '重复号码' : $number),
                'payer_name' => $membership ? 'Fictional payer ' . $n : null,
                'contact' => null,
                'check_number' => match (true) {
                    $membership => '08747',
                    $n === 2 => sprintf('%015d', $n),
                    default => $number,
                },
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
