<?php

use App\CheckCollect\ContractViolation;
use App\CheckCollect\Data\BatchView;
use App\CheckCollect\Data\CheckFormat;
use App\CheckCollect\Data\Manifest;
use App\CheckCollect\Fixtures\DemoDataset;
use App\CheckCollect\Services\CheckEvidence;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\CheckVersions;
use App\Enums\StaffRole;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\Check;
use App\Models\CheckImage;
use App\Models\CheckVersion;
use App\Models\Evidence;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Models\User;
use Database\Seeders\DemoBatches;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\FakePdfBuilder;
use Spatie\LaravelPdf\Support\DummyPdf;
use Tests\Integration\FileBackedSqliteTestCase;

uses(FileBackedSqliteTestCase::class);

it('preserves an interrupted demo batch and requires a reset before reseeding', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'local');
    config(['tds.demo' => true, 'tds.demo_password' => bin2hex(random_bytes(16))]);
    Storage::fake('local');
    $location = Location::factory()->create(['slug' => DemoSeeder::MEMBER_SLUG]);
    $collector = User::factory()->create(['role' => StaffRole::Collector]);
    $batch = app(DemoBatches::class)->create(new DemoDataset(), 'baseline', $collector, $location);

    expect(fn() => $this->seed(DemoSeeder::class))->toThrow(RuntimeException::class, 'seeding was interrupted');
    expect(Batch::query()->sole()->public_id)->toBe($batch->public_id);
    $this->assertDatabaseCount('batch_reports', 0);
    $this->assertDatabaseCount('checks', 0);
});

it('recreates the Check Collect demo with every DEMO-2 scenario and intact evidence', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'local');
    $this->withoutVite();
    $password = bin2hex(random_bytes(16));
    config(['tds.demo' => true, 'tds.demo_password' => $password, 'app.display_timezone' => 'Asia/Tokyo']);
    $disk = Storage::fake('local');
    Pdf::swap(new class extends FakePdfBuilder {
        public function save(string $path): self
        {
            parent::save($path);
            file_put_contents($path, DummyPdf::content());

            return $this;
        }
    });
    $dataset = new DemoDataset();
    $manifest = json_decode(File::get(app_path('CheckCollect/Fixtures/demo.json')), true, flags: JSON_THROW_ON_ERROR);
    $this->seed(DemoSeeder::class);
    expect(config('app.display_timezone'))->toBe('Asia/Tokyo');

    expect(Location::query()->count())->toBe(1);
    $location = Location::query()->sole();
    expect($location->slug)
        ->toBe(DemoSeeder::MEMBER_SLUG)
        ->toBe($manifest['member_slug'])
        ->and($location->active)
        ->toBeTrue()
        ->and($location->front_required)
        ->toBeTrue()
        ->and($location->back_required)
        ->toBeTrue();
    $this->artisan('tds:demo-member-slug')->expectsOutput($location->slug)->assertSuccessful();
    $this->get('/s/' . $location->slug)->assertOk();

    assertDemoSeedCatalogAndRows($dataset, $location, $password);
    expect(Check::query()->count())->toBe($manifest['coverage']['checks']);
    expect(Check::query()->where('check_number_sort', '<', CheckFormat::numberSort('0002'))->count())->toBe(0);

    assertDemoSeedCounts($manifest['coverage']);
    assertDemoSeedEvidence();
    assertDemoSeedExceptions($dataset);
    assertDemoSeedBatches($dataset);
    $snapshot = demoSeedSnapshot();
    $ids = Check::query()->orderBy('member_name')->pluck('public_id')->all();

    $collector = User::query()->where('role', 'collector')->sole();
    $secretary = User::query()->where('role', 'secretary')->sole();
    $baseline = Batch::query()->where('title', $dataset->batches['baseline']['title'])->sole();
    $prepared = Batch::query()->where('title', $dataset->batches['multi_day_prepared']['title'])->sole();
    $this->actingAs($secretary);
    $this->get('/secretary/batches/' . $baseline->public_id)->assertOk();
    $this->get('/secretary/batches/' . $prepared->public_id)->assertNotFound();
    $this->get('/batches/' . $baseline->public_id . '/reports/1/pdf')->assertNotFound();
    $this->get('/batches/' . $baseline->public_id . '/reports/2/pdf')->assertOk();

    $this->seed(DemoSeeder::class);
    expect(demoSeedSnapshot())
        ->toBe($snapshot)
        ->and(Check::query()->orderBy('member_name')->pluck('public_id')->all())
        ->toBe($ids);
    assertDemoSeedCounts($manifest['coverage']);

    foreach (['live_regular', 'live_same_number'] as $key) {
        $live = demoSeedCheck($dataset->samples[$key]);
        $transitions = new CheckTransitions();
        expect(static fn() => $transitions->transition($collector, $live->public_id, $live->revision, [
            'action' => 'accept',
        ]))->toThrow(ContractViolation::class);
        $received = $transitions->receive($collector, $live->public_id, $live->revision);
        $verified = $transitions->verify($collector, $live->public_id, $received->revision, [
            'verification' => 'verified',
            'note' => null,
        ]);
        $accepted = $transitions->transition($collector, $live->public_id, $verified->revision, ['action' => 'accept']);
        expect($accepted->status->value)->toBe('accepted')->and($accepted->batch_id)->toBeNull();
    }
    $this->seed(DemoSeeder::class);
    expect(demoSeedCheck($dataset->samples['live_regular'])->status->value)->toBe('accepted');

    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    File::cleanDirectory($disk->path(''));
    $this->seed(DemoSeeder::class);
    expect(demoSeedSnapshot())
        ->toBe($snapshot)
        ->and(Check::query()->orderBy('member_name')->pluck('public_id')->all())
        ->not->toBe($ids);
    assertDemoSeedCounts($manifest['coverage']);
});

function assertDemoSeedCatalogAndRows(
    DemoDataset $dataset,
    Location $location,
    #[SensitiveParameter]
    string $password,
): void {
    expect(PurposeCategory::query()->count())->toBe(3);
    $purposes = PurposeCategory::query()->where('active', true)->orderBy('sort')->get();
    expect($purposes->map(static fn(PurposeCategory $p): array => [$p->name_zh, $p->name_en])->all())
        ->toBe(array_map(array_values(...), array_values($dataset->categories)));
    $purposeIds = array_combine(array_keys($dataset->categories), $purposes->pluck('id')->all());

    expect(User::query()->count())->toBe(3);
    foreach (StaffRole::cases() as $role) {
        $user = User::query()
            ->where('email', $role->value . '@cc.example.test')
            ->sole();
        expect($user->role)
            ->toBe($role)
            ->and($user->hasVerifiedEmail())
            ->toBeTrue()
            ->and(Hash::check($password, $user->getAuthPassword()))
            ->toBeTrue();
    }

    foreach ($dataset->all() as $key => $sample) {
        $check = demoSeedCheck($sample);
        $uncorrected = in_array($key, ['amount_pending', 'amount_staff_pending', 'live_amount_review'], true);
        expect($check->location_id)
            ->toBe($location->id)
            ->and($check->payer_name)
            ->toBe($sample['payer_name'])
            ->and($check->check_number)
            ->toBeString()
            ->toBe($sample['check_number'])
            ->and($check->check_date)
            ->toBe($sample['check_date'])
            ->and($check->amount_cents)
            ->toBe($uncorrected ? $sample['entered_amount_cents'] : $sample['amount_cents'])
            ->and($check->purpose_category_id)
            ->toBe($purposeIds[$sample['purpose']] ?? null)
            ->and($check->front_required)
            ->toBeTrue()
            ->and($check->back_required)
            ->toBe($key !== 'missing_back')
            ->and($check->submitted_at)
            ->not
            ->toBeNull()
            ->and(CheckEvidence::complete($check))
            ->toBeTrue();
    }
}

function demoSeedCheck(array $sample): Check
{
    return Check::query()->where('member_name', $sample['member_name'])->sole();
}

function assertDemoSeedCounts(array $coverage): void
{
    foreach ([
        'source' => 'source',
        'status' => 'status',
        'custody' => 'custody',
        'verification' => 'verification',
    ] as $key => $column) {
        $actual = DB::table('checks')
            ->groupBy($column)
            ->selectRaw("{$column}, COUNT(*) AS n")
            ->pluck('n', $column)
            ->all();
        expect($actual)->toEqual($coverage[$key]);
    }
    expect(DB::table('batches')->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status')->all())
        ->toEqual($coverage['batch_status']);
    expect(CheckImage::query()->where('status', 'current')->count())
        ->toBe($coverage['photos'])
        ->and(CheckImage::query()->count())
        ->toBe($coverage['photo_version_rows'])
        ->and(Evidence::query()->whereNotNull('signature_path')->count())
        ->toBe($coverage['member_signatures'])
        ->and(CheckVersion::query()->count())
        ->toBe($coverage['check_versions'])
        ->and(Evidence::query()->count())
        ->toBe($coverage['evidence'])
        ->and(BatchReport::query()->count())
        ->toBe($coverage['report_revisions'])
        ->and(BatchReport::query()->whereNotNull('invalidated_at')->count())
        ->toBe($coverage['invalidated_reports'])
        ->and(DB::table('batch_amendments')->count())
        ->toBe($coverage['amendments'])
        ->and(DB::table('batch_handovers')->count())
        ->toBe($coverage['handovers']);
    expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
}

function assertDemoSeedEvidence(): void
{
    $disk = Storage::disk('local');
    $photoPaths = [];
    foreach (CheckImage::query()->get()->unique('path') as $image) {
        $photoPaths[] = $image->path;
        $jpg = $disk->get($image->path);
        expect($jpg)->not->toBeNull();
        expect(hash('sha256', $jpg))
            ->toBe($image->sha256)
            ->and(getimagesizefromstring($jpg))
            ->toMatchArray([0 => 1680, 1 => 1000, 'mime' => 'image/jpeg']);
    }
    expect($disk->allFiles('images'))->toEqualCanonicalizing($photoPaths);

    $signaturePaths = [];
    foreach (Evidence::query()->get() as $evidence) {
        $check = Check::query()->findOrFail($evidence->check_id);
        $payload = json_decode($evidence->payload, true, flags: JSON_THROW_ON_ERROR);
        $imageHashes = DB::table('check_images')
            ->where('check_id', $check->id)
            ->where('check_version', $evidence->version)
            ->pluck('sha256', 'side')
            ->all();
        expect(hash('sha256', $evidence->payload))
            ->toBe($evidence->review_digest)
            ->and($payload['check_public_id'])
            ->toBe($check->public_id)
            ->and($payload['check_version'])
            ->toBe($evidence->version)
            ->and($payload['images'])
            ->toEqual(['front' => null, 'back' => null, ...$imageHashes])
            ->and($evidence->type->value)
            ->toBe($check->source->value === 'member' ? 'member_ack' : 'staff_attestation');
        if ($check->source->value === 'staff') {
            expect($evidence->signature_path)
                ->toBeNull()
                ->and($evidence->attested_by)
                ->toBe($check->created_by_user_id);

            continue;
        }

        $signaturePaths[] = $evidence->signature_path;
        $png = $disk->get($evidence->signature_path);
        expect($png)->not->toBeNull();
        expect(hash('sha256', $png))
            ->toBe($evidence->signature_sha256)
            ->and(getimagesizefromstring($png))
            ->toMatchArray(['mime' => 'image/png']);
    }
    expect($disk->allFiles('signatures'))->toEqualCanonicalizing($signaturePaths);
}

function assertDemoSeedExceptions(DemoDataset $dataset): void
{
    $samples = $dataset->samples;
    foreach ($dataset->liveSamples as $live) {
        $check = demoSeedCheck($samples[$live]);
        expect($check->status->value)
            ->toBe('submitted')
            ->and($check->custody->value)
            ->toBe('not_received')
            ->and($check->verification->value)
            ->toBe('unverified')
            ->and($check->possible_duplicate_of_id)
            ->toBeNull()
            ->and($check->batch_id)
            ->toBeNull();
    }
    $first = demoSeedCheck($samples['live_regular']);
    $second = demoSeedCheck($samples['live_same_number']);
    expect($first->check_number)
        ->toBe($second->check_number)
        ->and($first->payer_name)
        ->not->toBe($second->payer_name)->and($first->amount_cents)
        ->not->toBe($second->amount_cents)->and(CheckVersions::hashes($first, 1)['front'])
        ->not->toBe(CheckVersions::hashes($second, 1)['front']);

    assertDemoSeedCorrections($dataset);

    $missing = demoSeedCheck($samples['missing_back']);
    expect($missing->status->value)
        ->toBe('on_hold')
        ->and($missing->custody->value)
        ->toBe('received')
        ->and(CheckVersions::hashes($missing, 1)['back'])
        ->toBeNull();

    $unclear = demoSeedCheck($samples['unclear_front']);
    expect($unclear->status->value)
        ->toBe('on_hold')
        ->and($unclear->verification->value)
        ->toBe('discrepancy')
        ->and($unclear->verification_note)
        ->toContain('模糊');
    assertDemoSeedBlur($unclear);

    $quick = demoSeedCheck($samples['quick_entry']);
    expect($quick->source->value)
        ->toBe('staff')
        ->and($quick->status->value)
        ->toBe('accepted')
        ->and($quick->custody->value)
        ->toBe('received')
        ->and($quick->batch_id)
        ->toBeNull();
    $custom = demoSeedCheck($samples['custom_purpose']);
    expect($custom->custom_purpose)->toBe($dataset->customPurpose)->and($custom->purpose_category_id)->toBeNull();
    $awaitingReplacement = demoSeedCheck($samples['replacement_pending']);
    expect($awaitingReplacement->status->value)->toBe('replacement_required');

    foreach (['returned' => 'returned_to_member', 'cancelled' => 'not_received'] as $outcome => $custody) {
        $original = demoSeedCheck($samples[$outcome . '_predecessor']);
        $replacement = demoSeedCheck($samples[$outcome . '_successor']);
        expect($original->status->value)
            ->toBe($outcome)
            ->and($original->custody->value)
            ->toBe($custody)
            ->and($replacement->replaces_check_id)
            ->toBe($original->id)
            ->and($replacement->status->value)
            ->toBe('accepted');
    }
    $returned = demoSeedCheck($samples['returned']);
    expect($returned->status->value)->toBe('returned')->and($returned->replaces_check_id)->toBeNull();
    $candidate = demoSeedCheck($samples['duplicate_candidate']);
    $original = demoSeedCheck($samples['duplicate_original']);
    expect($candidate->status->value)
        ->toBe('submitted')
        ->and($candidate->possible_duplicate_of_id)
        ->toBe($original->id)
        ->and($candidate->duplicate_dismissed_by)
        ->toBeNull();
}

function assertDemoSeedCorrections(DemoDataset $dataset): void
{
    $samples = $dataset->samples;
    foreach (['amount_pending' => 'member', 'amount_staff_pending' => 'staff'] as $key => $source) {
        expect(demoSeedCheck($samples[$key])->source->value)->toBe($source);
        $pending = demoSeedCheck($samples[$key]);
        expect($pending->status->value)
            ->toBe('correction_required')
            ->and($pending->verification->value)
            ->toBe('discrepancy')
            ->and($pending->current_version)
            ->toBe(1)
            ->and(CheckVersions::values(CheckVersions::pending($pending))['amount_cents'])
            ->toBe($samples[$key]['amount_cents'])
            ->and(CheckEvidence::ownEvidence($pending, 2))
            ->toBeNull();
    }

    foreach (['amount_member_corrected', 'amount_staff_corrected'] as $key) {
        $check = demoSeedCheck($samples[$key]);
        $old = CheckEvidence::ownEvidence($check, 1);
        $new = CheckEvidence::ownEvidence($check, 2);
        expect($check->current_version)
            ->toBe(2)
            ->and($check->status->value)
            ->toBe('accepted')
            ->and(CheckVersions::version($check, 1)->status->value)
            ->toBe('superseded')
            ->and($old->superseded_at)
            ->not
            ->toBeNull()
            ->and($new->superseded_at)
            ->toBeNull()
            ->and(json_decode($old->payload, true)['amount_cents'])
            ->toBe($samples[$key]['entered_amount_cents'])
            ->and(json_decode($new->payload, true)['amount_cents'])
            ->toBe($samples[$key]['amount_cents']);
    }
    $signed = demoSeedCheck($samples['amount_member_corrected']);
    expect(CheckEvidence::ownEvidence($signed, 1)->signature_sha256)
        ->not
        ->toBe(CheckEvidence::ownEvidence($signed, 2)->signature_sha256);
}

function assertDemoSeedBlur(Check $check): void
{
    $photo = CheckImage::query()->where('check_id', $check->id)->where('side', 'front')->sole();
    $gd = imagecreatefromstring(Storage::disk('local')->get($photo->path));
    // Compare sharp horizontal edges at the payer/date, SAMPLE/VOID marking and MICR line.
    $sharpEdges = static function (int $left, int $top, int $right, int $bottom) use ($gd): int {
        $edges = 0;
        for ($x = $left; $x < $right; $x++) {
            for ($y = $top; $y < $bottom; $y += 2) {
                $current = imagecolorat($gd, $x, $y) & 255;
                $previous = imagecolorat($gd, $x - 1, $y) & 255;
                $edges += (int) (abs($current - $previous) > 60);
            }
        }

        return $edges;
    };
    expect($sharpEdges(150, 365, 700, 405))
        ->toBeLessThan(40)
        ->and($sharpEdges(985, 365, 1420, 405))
        ->toBeLessThan(40)
        ->and($sharpEdges(238, 515, 1205, 605))
        ->toBeGreaterThan(1000)
        ->and($sharpEdges(150, 760, 755, 806))
        ->toBeGreaterThan(1000);
}

function assertDemoSeedBatches(DemoDataset $dataset): void
{
    $collector = User::query()->where('role', 'collector')->sole();
    foreach ($dataset->batches as $key => $sample) {
        $batch = Batch::query()->where('title', $sample['title'])->sole();
        $checks = Check::query()->where('batch_id', $batch->id)->orderBy('check_number_sort')->get();
        $first = $dataset->bulk($sample['first']);
        $last = $dataset->bulk($sample['last']);
        $detail = BatchView::detail($batch, $collector);
        expect($batch->code)
            ->toBe($sample['code'])
            ->and($batch->status->value)
            ->toBe($sample['status'])
            ->and($batch->report_heading)
            ->toBe($sample['report_heading'])
            ->and($checks->pluck('member_name')->first())
            ->toBe($first['member_name'])
            ->and($checks->pluck('member_name')->last())
            ->toBe($last['member_name'])
            ->and($checks->count())
            ->toBe($sample['count'])
            ->and($checks->sum('amount_cents'))
            ->toBe($sample['total_cents'])
            ->and($detail['effective_revision'])
            ->toBe($sample['effective_revision']);
        if ($key === 'multi_day_prepared') {
            expect($checks->pluck('check_date')->unique()->sort()->values()->all())
                ->toBe(['2026-06-17', '2026-06-18', '2026-06-19'])
                ->and(
                    $checks
                        ->map(static fn(Check $check): string => substr($check->accepted_at, 0, 10))
                        ->unique()
                        ->count(),
                )
                ->toBe(3);
        }
        foreach (BatchView::reports($batch)->get() as $report) {
            $pdf = Storage::disk('local')->get($report->pdf_path);
            $manifest = Manifest::read($report);
            expect($pdf)
                ->toStartWith('%PDF-')
                ->and(hash('sha256', $pdf))
                ->toBe($report->pdf_sha256)
                ->and($manifest['totals'])
                ->toEqual($detail['totals'])
                ->and(array_column($manifest['rows'], 'check_public_id'))
                ->toBe($checks->pluck('public_id')->all());
        }
    }
    $baseline = Batch::query()->where('title', $dataset->batches['baseline']['title'])->sole();
    $originals = BatchView::reports($baseline)->get()->keyBy('report_revision');
    expect($originals[1]->invalidation_reason)
        ->not
        ->toBeNull()
        ->and($originals[2]->invalidated_at)
        ->toBeNull()
        ->and($originals[3]->base_report_revision)
        ->toBe(2)
        ->and(BatchView::summary($originals[3])['handover'])
        ->toBeNull()
        ->and(Manifest::read($originals[2])['rows'][0]['notes'])
        ->toBeNull()
        ->and(Manifest::read($originals[3])['rows'][0]['notes'])
        ->toBe('演示 · 已复核纸质清单');
    $weekend = Batch::query()->where('title', $dataset->batches['amended_submitted']['title'])->sole();
    expect(DB::table('batch_handovers')->where('batch_id', $baseline->id)->pluck('kind', 'report_revision')->all())
        ->toBe([2 => 'initial'])
        ->and(
            DB::table('batch_handovers')
                ->where('batch_id', $weekend->id)
                ->orderBy('report_revision')
                ->pluck('kind', 'report_revision')
                ->all(),
        )
        ->toBe([1 => 'initial', 2 => 'amended']);
}

function demoSeedSnapshot(): array
{
    return [
        DB::table('checks')
            ->orderBy('member_name')
            ->get([
                'member_name',
                'payer_name',
                'source',
                'check_number',
                'check_date',
                'amount_cents',
                'custody',
                'status',
                'verification',
                'current_version',
                'revision',
                'created_at',
                'accepted_at',
            ])
            ->map(static fn(object $row): array => (array) $row)
            ->all(),
        DB::table('check_images')
            ->join('checks', 'checks.id', '=', 'check_images.check_id')
            ->orderBy('checks.member_name')
            ->orderBy('check_version')
            ->orderBy('side')
            ->pluck('sha256')
            ->all(),
        DB::table('evidence')
            ->join('checks', 'checks.id', '=', 'evidence.check_id')
            ->whereNotNull('signature_sha256')
            ->orderBy('checks.member_name')
            ->orderBy('version')
            ->pluck('signature_sha256')
            ->all(),
        DB::table('batches')
            ->orderBy('code')
            ->get(['code', 'title', 'revision', 'status', 'submitted_at'])
            ->map(static fn(object $row): array => (array) $row)
            ->all(),
    ];
}
