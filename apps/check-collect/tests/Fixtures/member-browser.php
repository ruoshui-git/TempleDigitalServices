<?php

use App\CheckCollect\Services\CheckCorrections;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\MemberWorkflow;
use App\Enums\GrantKind;
use App\Models\Check;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (!app()->environment('testing') || !is_file((string) config('database.connections.sqlite.database'))) {
    throw new RuntimeException('The browser fixtures require a disposable, migrated SQLite database.');
}

$collector = User::query()->where('email', 'collector@cc.example.test')->sole();
switch ($argv[1] ?? null) {
    case 'catalog':
        $location = Location::factory()->create([
            'name' => '演示收款点',
            'front_required' => true,
            'back_required' => true,
        ]);
        if (!PurposeCategory::query()->where('name_en', 'Lamp offering')->exists()) {
            PurposeCategory::factory()->create([
                'name_zh' => '香灯供养',
                'name_en' => 'Lamp offering',
                'active' => true,
            ]);
        }
        echo json_encode(['slug' => $location->slug], JSON_THROW_ON_ERROR);
        break;
    case 'correction':
    case 'replacement':
        $kind = $argv[1] === 'correction' ? GrantKind::Correction : GrantKind::Replacement;
        $check = Check::query()
            ->where('public_id', $argv[2] ?? null)
            ->sole();
        $changed = new CheckTransitions()->transition($collector, $check->public_id, $check->revision, [
            'action' => 'require_' . $kind->value,
            'reason' => 'Fictional browser test',
            ...($kind === GrantKind::Correction ? ['fields' => ['amount', 'purpose', 'front']] : []),
        ]);
        if ($kind === GrantKind::Correction) {
            $changed = new CheckCorrections()->editPurpose($collector, $check->public_id, $changed->revision, [
                'kind' => 'custom',
                'label' => 'Fictional winter offering',
            ]);
        }
        echo json_encode(
            new MemberWorkflow()->issue(
                $collector,
                $check->public_id,
                $changed->revision,
                $kind,
                'Fictional browser test',
            ),
            JSON_THROW_ON_ERROR,
        );
        break;
    default:
        throw new RuntimeException('Unknown member browser fixture operation.');
}
