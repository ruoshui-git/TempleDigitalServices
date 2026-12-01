<?php

use App\CheckCollect\ContractError;
use App\CheckCollect\ContractViolation;
use App\CheckCollect\Data\AmendmentInput;
use App\CheckCollect\Data\BatchInput;
use App\CheckCollect\Data\CanonicalDocument;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\HandoverInput;
use App\CheckCollect\Data\MemberSubmit;
use App\CheckCollect\Services\BatchPublication;
use App\CheckCollect\Services\BatchTransitions;
use App\CheckCollect\Services\Catalog;
use App\CheckCollect\Services\CheckCorrections;
use App\CheckCollect\Services\CheckEvidence;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\CheckVersions;
use App\CheckCollect\Services\DraftPurge;
use App\CheckCollect\Services\FileAccess;
use App\CheckCollect\Services\MemberWorkflow;
use App\CheckCollect\Services\QuickEntry;
use App\CheckCollect\Services\RenderActivity;
use App\Enums\CheckStatus;
use App\Enums\GrantKind;
use App\Enums\PhotoSide;
use App\Enums\StaffRole;
use App\Enums\Verification;
use App\Models\Batch;
use App\Models\Check;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\IdempotencyException;
use App\Support\Locale;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Integration\FileBackedSqliteTestCase;

uses(FileBackedSqliteTestCase::class);

beforeEach(function (): void {
    Storage::fake('local');
});

function ccDenied(ContractError $expected, Closure $action): ContractViolation
{
    try {
        $action();
    } catch (ContractViolation $error) {
        expect($error->error)->toBe($expected)->and($error->getStatusCode())->toBe($expected->status());

        return $error;
    } catch (IdempotencyException $error) {
        expect($error->errorCode)->toBe($expected->value)->and($error->getStatusCode())->toBe($expected->status());

        return new ContractViolation($expected, null);
    }
    throw new RuntimeException('The domain action was unexpectedly allowed.');
}

/** @return array{User, User, User, array<string, mixed>, array<string, mixed>} */
function ccSetup(bool $photos = false): array
{
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $collector = User::factory()->create(['role' => StaffRole::Collector]);
    $secretary = User::factory()->create(['role' => StaffRole::Secretary]);
    $catalog = new Catalog();
    $location = $catalog->location($admin, [
        'name' => 'Fictional collection box',
        'active' => true,
        'required' => ['front' => $photos, 'back' => false],
    ]);
    $purpose = $catalog->purpose($admin, [
        'name_zh' => '演示捐款',
        'name_en' => 'Fictional donation',
        'active' => true,
        'sort' => 0,
    ]);

    return [$admin, $collector, $secretary, $location, $purpose];
}

/** @return array<string, mixed> */
function ccQuick(array $location, array $purpose, string $number = '000073', bool $accept = true): array
{
    return [
        'location_public_id' => $location['public_id'],
        'values' => [
            'member_name' => 'Fictional member',
            'payer_name' => null,
            'contact' => null,
            'check_number' => $number,
            'check_date' => '2026-01-01',
            'amount' => '23.45',
            'purpose' => ['kind' => 'category', 'purpose_category_id' => $purpose['public_id']],
            'notes' => null,
            'staff_notes' => null,
        ],
        'custody' => 'received',
        'verification' => ['verification' => 'verified', 'note' => null],
        'accept' => $accept,
        'replaces_check_id' => null,
        'override' => null,
        'attestation' => ['intent' => true],
    ];
}

function ccImage(bool $signature = false, int $sample = 0): string
{
    $side = $signature ? 24 : 900;
    $image = imagecreatetruecolor($side, $side);
    imagefill($image, 0, 0, 0xFFFFFF);
    if ($signature) {
        imageline($image, 1, 2, 22, 9, 0x111111);
    } else {
        imagestring($image, 5, 12, 30, 'SAMPLE / VOID ' . $sample, 0x111111);
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** @return array{MemberWorkflow, string, array<string, mixed>} */
function ccDraft(array $location, array $purpose, string $number = '000073'): array
{
    $member = new MemberWorkflow();
    $draft = $member->start($location['slug'], Locale::Chinese);
    $token = $draft['credential']->token();
    $draft = $member->edit($token, $draft['draft']['public_id'], Locale::Chinese, 1, [
        'member_name' => ' Fictional member ',
        'check_number' => $number,
        'check_date' => '2026-01-01',
        'amount' => '23.45',
        'purpose_category_id' => $purpose['public_id'],
    ]);

    return [$member, $token, $draft];
}

function ccSignature(int $revision, string $digest): MemberSubmit
{
    return MemberSubmit::from([
        'expected_revision' => $revision,
        'review_digest' => $digest,
        'signature_png' => base64_encode(ccImage(signature: true)),
        'intent' => true,
    ]);
}

function ccBatch(User $collector, array $location, string $title = 'Fictional batch'): Batch
{
    return new BatchTransitions()->create($collector, BatchInput::from([
        'title' => $title,
        'report_heading' => 'Fictional report',
        'notes' => null,
        'location_public_id' => $location['public_id'],
    ]));
}

function ccKey(): string
{
    return (string) Str::ulid();
}

function ccRender(CanonicalDocument $manifest, string $path): void
{
    file_put_contents($path, '%PDF-1.7' . "\n% Fictional stand-in " . $manifest->sha256);
}

it('validates catalog roles and snapshots side requirements when the draft is created', function (): void {
    [$admin, $collector, , $location, $purpose] = ccSetup(photos: true);
    $catalog = new Catalog();
    ccDenied(ContractError::Capability, static fn() => $catalog->location($collector, []));
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $catalog->location(
        $admin,
        [
            'name' => 'Fictional box closed',
            'active' => false,
            'required' => ['front' => false, 'back' => true],
        ],
        $location['public_id'],
    );

    expect($location['slug'])
        ->toMatch('/^[a-z2-7]{10}$/')
        ->and($member->draft($token, $draft['public_id'], Locale::English)['draft']['required'])
        ->toBe(['front' => true, 'back' => false]);
    ccDenied(ContractError::Scope, static fn() => $member->start($location['slug'], Locale::English));
    ccDenied(ContractError::AttachmentRequired, static fn() => $member->review(
        $token,
        $draft['public_id'],
        Locale::English,
        2,
    ));
});

it('signs exact review bytes, permits only exact successful receipt replay, and expires both authorities', function (): void {
    [$admin, $collector, $secretary, $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $id = $draft['public_id'];
    $review = $member->review($token, $id, Locale::Chinese, 2);
    $stale = ccDenied(ContractError::StaleRevision, static fn() => $member->review($token, $id, Locale::Chinese, 1));
    expect($stale->snapshot['revision'])->toBe(2);
    expect($review['payload']['amount_display'])
        ->toBe('$23.45')
        ->and($review['payload']['check_number'])
        ->toBe('000073')
        ->and($review['payload']['payer_name'])
        ->toBeNull()
        ->and($review['payload']['images'])
        ->toBe(['front' => null, 'back' => null]);
    $badKey = ccKey();
    ccDenied(ContractError::ReviewStale, static fn() => $member->submit(
        $token,
        $id,
        Locale::Chinese,
        $badKey,
        ccSignature(2, str_repeat('a', 64)),
    ));
    $key = ccKey();
    $input = ccSignature(2, $review['review_digest']);
    $completed = $member->submit($token, $id, Locale::Chinese, $key, $input);
    $receiptToken = $completed['credential']->token();
    expect($completed['receipt'])
        ->toBe($member->receipt($receiptToken, Locale::Chinese, $id))
        ->and($completed['credential']->expiresAt)
        ->toBe($member->submit($receiptToken, $id, Locale::Chinese, $key, $input)['credential']->expiresAt)
        ->and($member->submit($token, $id, Locale::English, $key, $input)['credential']->token())
        ->toBe($receiptToken);
    ccDenied(ContractError::Scope, static fn() => $member->submit(
        $receiptToken,
        $id,
        Locale::Chinese,
        ccKey(),
        $input,
    ));
    ccDenied(ContractError::Scope, static fn() => $member->submit(
        $token,
        $id,
        Locale::Chinese,
        $key,
        ccSignature(1, $review['review_digest']),
    ));
    ccDenied(ContractError::Scope, static fn() => $member->submit($token, $id, Locale::Chinese, $badKey, $input));
    ccDenied(ContractError::Scope, static fn() => $member->draft($token, $id, Locale::Chinese));

    $assets = new FileAccess();
    $ack = $assets->direct($collector, $id, 1, 'acknowledgment');
    expect($ack->bytes)
        ->toBe(new CanonicalDocument($review['payload'])->bytes)
        ->and($ack->sha256)
        ->toBe($review['review_digest'])
        ->and($assets->direct($admin, $id, 1, 'signature')->sha256)
        ->toBe(hash('sha256', ccImage(signature: true)))
        ->and(DB::table('member_grants')->where('token_hash', $receiptToken)->exists())
        ->toBeFalse()
        ->and(DB::table('check_events')->count())
        ->toBe(1);
    ccDenied(ContractError::Scope, static fn() => $assets->direct($secretary, $id, 1, 'acknowledgment'));
    ccDenied(ContractError::Scope, static fn() => $assets->direct($collector, $id, 2, 'acknowledgment'));

    $this->travel(24)->hours();
    ccDenied(ContractError::Scope, static fn() => $member->submit($token, $id, Locale::Chinese, $key, $input));
    ccDenied(ContractError::Scope, static fn() => $member->receipt($receiptToken, Locale::Chinese));
});

it('rejects a holding state or wrong scope before exposing mutations and stages member corrections with retained history', function (): void {
    [, $collector, $secretary, $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $id = $draft['public_id'];
    $oldReview = $member->review($token, $id, Locale::English, 2);
    $submit = ccSignature(2, $oldReview['review_digest']);
    $oldKey = ccKey();
    $oldReceipt = $member->submit($token, $id, Locale::English, $oldKey, $submit)['credential']->token();
    $checks = new CheckTransitions();
    ccDenied(ContractError::Capability, static fn() => $checks->receive($secretary, $id, 1));
    ccDenied(ContractError::Transition, static fn() => $checks->transition($collector, $id, 3, ['action' => 'accept']));
    ccDenied(ContractError::Transition, static fn() => $checks->transition($collector, $id, 3, [
        'action' => 'return',
        'reason' => 'Fictional return before receipt',
    ]));
    ccDenied(ContractError::Transition, static fn() => $checks->verify($collector, $id, 3, [
        'verification' => 'verified',
        'note' => null,
    ]));
    $check = $checks->receive($collector, $id, 3);
    ccDenied(ContractError::Transition, static fn() => $checks->receive($collector, $id, $check->revision));
    $check = $checks->verify($collector, $id, $check->revision, ['verification' => 'verified', 'note' => null]);
    $check = $checks->transition($collector, $id, $check->revision, [
        'action' => 'hold',
        'reason' => 'Fictional review',
    ]);
    $check = $checks->transition($collector, $id, $check->revision, [
        'action' => 'require_correction',
        'reason' => 'Fictional correction',
        'fields' => ['amount'],
    ]);
    ccDenied(ContractError::Transition, static fn() => $checks->transition($collector, $id, $check->revision, [
        'action' => 'require_correction',
        'reason' => 'Fictional repeated correction',
        'fields' => ['amount'],
    ]));
    ccDenied(ContractError::Transition, static fn() => new CheckCorrections()->promote(
        $collector,
        $id,
        $check->revision,
        ['intent' => true],
    ));
    $issue = $member->issue($collector, $id, $check->revision, GrantKind::Correction, 'Fictional review link');
    $link = substr($issue['url'], strlen('/s/c/'));
    $cookie = $member->redeem($link);
    ccDenied(ContractError::Scope, static fn() => $member->redeem($link));
    ccDenied(ContractError::Scope, static fn() => $member->submit($oldReceipt, $id, Locale::Chinese, $oldKey, $submit));
    expect($member->fix($cookie->token()))->toBe([
        'kind' => 'correction',
        'draft_url' => '/s/drafts/' . $id,
        'affected_fields' => ['amount'],
    ]);
    $draft = $member->edit($cookie->token(), $id, Locale::English, $issue['revision'], ['amount' => '24.00']);
    $check = $checks->editNotes($collector, $id, $draft['revision'], [
        'contact' => null,
        'notes' => 'Private fictional notes',
        'staff_notes' => null,
    ]);
    expect($check->amount_cents)->toBe(2345);
    $review = $member->review($cookie->token(), $id, Locale::English, $check->revision);
    $member->submit(
        $cookie->token(),
        $id,
        Locale::English,
        ccKey(),
        ccSignature($check->revision, $review['review_digest']),
    );
    $check->refresh();
    expect($check->status)
        ->toBe(CheckStatus::Submitted)
        ->and($check->current_version)
        ->toBe(2)
        ->and($check->amount_cents)
        ->toBe(2400)
        ->and($check->verification)
        ->toBe(Verification::Unverified)
        ->and($check->notes)
        ->toBe('Private fictional notes')
        ->and(CheckEvidence::ownEvidence($check, 1)->review_digest)
        ->toBe($oldReview['review_digest'])
        ->and(CheckEvidence::ownEvidence($check, 1)->superseded_at)
        ->not
        ->toBeNull()
        ->and(CheckView::detail($check)['versions'][0]['version'])
        ->toBe(2);
});

it('serializes per-side uploads and copies slots to a pending version without charging its upload limit', function (): void {
    [, $collector, , $location, $purpose] = ccSetup(photos: true);
    $checks = new CheckTransitions();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, accept: false), [
        'front' => ccImage(),
    ]);
    $old = CheckVersions::hashes($check, 1)['front'];
    $check = new CheckCorrections()->photo(
        $collector,
        $check->public_id,
        $check->revision,
        PhotoSide::Front,
        ccImage(sample: 1),
        'Fictional photo correction',
    );
    expect($check->status)
        ->toBe(CheckStatus::CorrectionRequired)
        ->and(CheckVersions::hashes($check, 1)['front'])
        ->toBe($old)
        ->and(CheckVersions::hashes($check, 2)['front'])
        ->not->toBe($old);
    for ($i = 2; $i <= 6; $i++) {
        $check = new CheckCorrections()->photo(
            $collector,
            $check->public_id,
            $check->revision,
            PhotoSide::Front,
            ccImage(sample: $i),
        );
    }
    $before = count(Storage::disk('local')->allFiles());
    ccDenied(ContractError::ImageLimit, static fn() => new CheckCorrections()->photo(
        $collector,
        $check->public_id,
        $check->revision,
        PhotoSide::Front,
        ccImage(sample: 7),
    ));
    expect(count(Storage::disk('local')->allFiles()))
        ->toBe($before)
        ->and(DB::table('check_images')->where('check_version', 2)->count())
        ->toBe(7);
    $check = new CheckCorrections()->promote($collector, $check->public_id, $check->revision, ['intent' => true]);
    expect($check->verification)
        ->toBe(Verification::Unverified)
        ->and($check->current_version)
        ->toBe(2)
        ->and(new FileAccess()->direct($collector, $check->public_id, 1, 'front', $old)->sha256)
        ->toBe($old);
});

it('retains verification across notes-only promotion and denies terminal edits', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $checks = new CheckTransitions();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, accept: false));
    $check = $checks->transition($collector, $check->public_id, 1, [
        'action' => 'require_correction',
        'reason' => 'Fictional correction',
        'fields' => ['amount'],
    ]);
    $check = new CheckCorrections()->stage($collector, $check->public_id, 2, ['amount' => '23.45']);
    $check = $checks->editNotes($collector, $check->public_id, 3, [
        'contact' => null,
        'notes' => 'Updated fictional note',
        'staff_notes' => null,
    ]);
    $check = new CheckCorrections()->promote($collector, $check->public_id, 4, ['intent' => true]);
    expect($check->verification)->toBe(Verification::Verified)->and($check->notes)->toBe('Updated fictional note');
    ccDenied(ContractError::Transition, static fn() => $checks->transition($collector, $check->public_id, 5, [
        'action' => 'cancel',
        'reason' => 'Fictional',
    ]));
    $check = $checks->transition($collector, $check->public_id, 5, [
        'action' => 'return',
        'reason' => 'Fictional return',
    ]);
    expect($check->status)->toBe(CheckStatus::Returned);
    ccDenied(ContractError::Transition, static fn() => $checks->editNotes($collector, $check->public_id, 6, [
        'contact' => null,
        'notes' => null,
        'staff_notes' => null,
    ]));
});

it('revalidates advisory duplicates and makes a rejected quick entry atomic', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $checks = new CheckTransitions();
    [, , $draft] = ccDraft($location, $purpose);
    $first = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose));
    expect($first->status)->toBe(CheckStatus::Accepted)->and($first->possible_duplicate_of_id)->toBeNull();
    ccDenied(ContractError::Transition, static fn() => $checks->dismissDuplicate(
        $collector,
        $first->public_id,
        1,
        'Fictional check without a duplicate',
    ));
    ccDenied(ContractError::Duplicate, static fn() => new QuickEntry()->quickEntry($collector, ccQuick(
        $location,
        $purpose,
    )));
    expect(Check::query()->count())->toBe(2)->and(DB::table('evidence')->count())->toBe(1);
    $second = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, accept: false));
    expect($second->possible_duplicate_of_id)->toBe($first->id);
    $second = $checks->dismissDuplicate($collector, $second->public_id, 1, 'Fictional duplicate explanation');
    $accepted = $checks->transition($collector, $second->public_id, 2, ['action' => 'accept']);
    expect($accepted->duplicate_dismissed_by)
        ->toBe($collector->id)
        ->and(Check::query()->where('public_id', $draft['public_id'])->first()->status)
        ->toBe(CheckStatus::Draft);
});

it('redeems issued replacement after closure, consumes its lineage and binds one live successor', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $checks = new CheckTransitions();
    $member = new MemberWorkflow();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, accept: false));
    $check = $checks->transition($collector, $check->public_id, 1, [
        'action' => 'require_replacement',
        'reason' => 'Fictional replacement',
    ]);
    ccDenied(ContractError::Transition, static fn() => $checks->transition($collector, $check->public_id, 2, [
        'action' => 'require_replacement',
        'reason' => 'Fictional repeated replacement',
    ]));
    $issue = $member->issue($collector, $check->public_id, 2, GrantKind::Replacement, 'Fictional link');
    $candidate = ccQuick($location, $purpose, '000075');
    $candidate['replaces_check_id'] = $check->public_id;
    ccDenied(ContractError::Successor, static fn() => new QuickEntry()->quickEntry($collector, $candidate));
    $check = $checks->transition($collector, $check->public_id, $issue['revision'], [
        'action' => 'return',
        'reason' => 'Fictional return',
    ]);
    $cookie = $member->redeem(substr($issue['url'], strlen('/s/c/')));
    $draft = $member->startReplacement($cookie->token(), $check->public_id, Locale::Chinese);
    expect(Check::query()->where('public_id', $draft['draft']['public_id'])->first()->replaces_check_id)
        ->toBe($check->id)
        ->and($check->refresh()->status)
        ->toBe(CheckStatus::Returned);
    ccDenied(ContractError::Scope, static fn() => $member->startReplacement(
        $cookie->token(),
        $check->public_id,
        Locale::Chinese,
    ));
    ccDenied(ContractError::Successor, static fn() => new QuickEntry()->quickEntry($collector, $candidate));
    $checks->transition($collector, $draft['draft']['public_id'], 1, [
        'action' => 'cancel',
        'reason' => 'Fictional cancelled replacement',
    ]);
    expect(new QuickEntry()->quickEntry($collector, $candidate)->status)->toBe(CheckStatus::Accepted);
});

it('checks both batch revisions and atomically detaches an accepted check on discrepancy', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $checks = new CheckTransitions();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose));
    $source = ccBatch($collector, $location);
    $destination = ccBatch($collector, $location, 'Fictional destination');
    $batches = new BatchTransitions();
    $source = $batches->add($collector, $source->public_id, 1, $check->public_id, 1);
    $conflict = ccDenied(ContractError::StaleRevision, static fn() => $batches->move(
        $collector,
        $source->public_id,
        2,
        $check->public_id,
        2,
        $destination->public_id,
        2,
    ));
    expect($conflict->snapshot['destination']['revision'])
        ->toBe(1)
        ->and($check->refresh()->revision)
        ->toBe(2)
        ->and($source->refresh()->revision)
        ->toBe(2);
    $move = $batches->move($collector, $source->public_id, 2, $check->public_id, 2, $destination->public_id, 1);
    expect($move['source']->revision)->toBe(3)->and($move['destination']->revision)->toBe(2);
    $check = $checks->verify($collector, $check->public_id, 3, [
        'verification' => 'discrepancy',
        'note' => 'Fictional discrepancy',
    ]);
    expect($check->status)
        ->toBe(CheckStatus::OnHold)
        ->and($check->batch_id)
        ->toBeNull()
        ->and($destination->refresh()->revision)
        ->toBe(3);
    ccDenied(ContractError::Transition, static fn() => $batches->add(
        $collector,
        $destination->public_id,
        3,
        $check->public_id,
        4,
    ));
});

it('withholds member data when another connection replaces the grant lineage or exact photo', function (
    string $resource,
): void {
    [, $collector, , $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $id = $draft['public_id'];
    $photo = $member->photo($token, $id, Locale::English, 2, PhotoSide::Front, ccImage());
    $review = $member->review($token, $id, Locale::English, $photo['revision']);
    $member->submit($token, $id, Locale::English, ccKey(), ccSignature($photo['revision'], $review['review_digest']));
    $checks = new CheckTransitions();
    $check = $checks->transition($collector, $id, $photo['revision'] + 1, [
        'action' => 'require_correction',
        'reason' => 'Fictional correction',
        'fields' => ['member_name', 'front'],
    ]);
    $first = $member->issue($collector, $id, $check->revision, GrantKind::Correction, 'Fictional first link');
    $old = $member->redeem(substr($first['url'], strlen('/s/c/')))->token();
    $next = $member->issue($collector, $id, $first['revision'], GrantKind::Correction, 'Fictional newer link');

    $access = new FileAccess();
    expect($member->draft($old, $id, Locale::English)['draft']['values']['member_name'])->toBe('Fictional member');
    $original = $access->memberPhoto($old, $id, PhotoSide::Front, Locale::English);
    expect($original->path)
        ->toBeNull()
        ->and($original->bytes)
        ->not
        ->toBeNull()
        ->and($original->sha256)
        ->toBe(hash('sha256', $original->bytes));

    config(['database.connections.contender' => config('database.connections.sqlite')]);
    expect(DB::connection('contender')->getPdo())->not->toBe(DB::connection('sqlite')->getPdo());
    $new = null;
    DB::listen(static function (QueryExecuted $query) use ($member, $id, $next, $old, $resource, &$new): void {
        if ($new !== null || $query->connectionName !== 'sqlite' || !str_contains($query->sql, '"member_grants"')) {
            return;
        }
        DB::setDefaultConnection('contender');
        try {
            $new = $resource === 'photo replaced under the same grant'
                ? $old
                : $member->redeem(substr($next['url'], strlen('/s/c/')))->token();
            $edited = $member->edit($new, $id, Locale::English, $next['revision'], [
                'member_name' => 'Fictional newer visitor',
            ]);
            $member->photo($new, $id, Locale::English, $edited['revision'], PhotoSide::Front, ccImage(sample: 1));
        } finally {
            DB::setDefaultConnection('sqlite');
        }
    });

    try {
        ccDenied(ContractError::Scope, static fn() => $resource === 'draft'
            ? $member->draft($old, $id, Locale::English)
            : $access->memberPhoto($old, $id, PhotoSide::Front, Locale::English));
        expect($new)
            ->toBeString()
            ->and($member->draft($new, $id, Locale::English)['draft']['values']['member_name'])
            ->toBe('Fictional newer visitor')
            ->and($access->memberPhoto($new, $id, PhotoSide::Front, Locale::English)->sha256)
            ->not->toBe($original->sha256);
    } finally {
        DB::purge('contender');
    }
})->with(['draft', 'photo', 'photo replaced under the same grant']);

it('prepares, reopens and submits immutable bytes while enforcing direct and manifest file policy', function (): void {
    [$admin, $collector, $secretary, $location, $purpose] = ccSetup(photos: true);
    $checks = new CheckTransitions();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose), ['front' => ccImage()]);
    $second = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, '000010'), ['front' => ccImage()]);
    $batches = new BatchTransitions();
    ccDenied(ContractError::Capability, static fn() => ccBatch($secretary, $location));
    $batch = ccBatch($collector, $location);
    $id = $batch->public_id;
    $stop = resolve(BatchPublication::class);
    ccDenied(ContractError::Transition, static fn() => $batches->reopen($collector, $id, 1, 'Fictional open batch'));
    ccDenied(ContractError::Transition, static fn() => $stop->prepare($collector, $id, 1, ccKey(), ccRender(...)));
    $batches->add($collector, $id, 1, $check->public_id, 1);
    $batches->add($collector, $id, 2, $second->public_id, 1);
    $firstKey = ccKey();
    $prepared = $stop->prepare($collector, $id, 3, $firstKey, ccRender(...));
    expect($prepared['batch']['status'])
        ->toBe('prepared')
        ->and($prepared['prepared_report']['report_revision'])
        ->toBe(1)
        ->and($prepared['prepared_report']['invalidated_at'])
        ->toBeNull();
    ccDenied(ContractError::BatchFrozen, static fn() => $batches->edit($collector, $id, 4, BatchInput::from([
        'title' => 'Fictional frozen batch',
        'report_heading' => 'Fictional report',
        'notes' => null,
    ], create: false)));
    ccDenied(ContractError::BatchFrozen, static fn() => $checks->transition($collector, $check->public_id, 2, [
        'action' => 'hold',
        'reason' => 'Fictional',
    ]));
    ccDenied(ContractError::Scope, static fn() => CheckCollectPolicy::batch($secretary, $id));
    ccDenied(ContractError::Scope, static fn() => new FileAccess()->pdf($secretary, $id, 1));
    $batches->reopen($collector, $id, 4, 'Fictional paper invalidation');
    $preparedAgain = $stop->prepare($collector, $id, 5, ccKey(), ccRender(...));
    $replayed = $stop->prepare($collector, $id, 3, $firstKey, static function (): never {
        throw new RuntimeException('Replay must use the original publication.');
    });
    expect($preparedAgain['prepared_report']['report_revision'])
        ->toBe(2)
        ->and($replayed['batch'])
        ->toBe($preparedAgain['batch'])
        ->and($replayed['prepared_report'])
        ->toBe([
            ...$prepared['prepared_report'],
            'invalidated_at' => CheckCollectPolicy::report($collector, $id, 1)->invalidated_at,
        ])
        ->and($replayed['prepared_report']['invalidated_at'])
        ->not->toBeNull();
    $original = CheckCollectPolicy::report($collector, $id, 2);
    new Catalog()->purpose(
        $admin,
        ['name_zh' => '新演示标签', 'name_en' => 'Fictional renamed purpose', 'active' => true, 'sort' => 0],
        $purpose['public_id'],
    );
    $confirmation = HandoverInput::from([
        'expected_revision' => 6,
        'selected_revision' => 2,
        'confirmation' => true,
    ], initial: true);
    $key = ccKey();
    ccDenied(ContractError::ReportRevision, static fn() => $stop->submit(
        $collector,
        $id,
        HandoverInput::from([
            'expected_revision' => 6,
            'selected_revision' => 1,
            'confirmation' => true,
        ], initial: true),
        ccKey(),
    ));
    $submitted = $stop->submit($collector, $id, $confirmation, $key);
    expect($submitted['effective_revision'])
        ->toBe(2)
        ->and($submitted)
        ->toBe($stop->submit($collector, $id, $confirmation, $key))
        ->and($submitted['manifest']['rows'][0]['check_number'])
        ->toBe('000010')
        ->and($submitted['manifest']['rows'][0]['purpose_label_en'])
        ->toBe('Fictional donation')
        ->and(hash('sha256', $original->manifest))
        ->toBe($submitted['report']['manifest_sha256']);
    $files = new FileAccess();
    ccDenied(ContractError::Scope, static fn() => $files->direct($admin, $check->public_id, 1, 'front'));
    ccDenied(ContractError::Scope, static fn() => $files->pdf($secretary, $id, 1));
    expect($files->pdf($collector, $id, 1)->path)
        ->not
        ->toBeNull()
        ->and($files->secretary($secretary, $id)['revisions'])
        ->toHaveCount(1);
    $hash = $submitted['manifest']['rows'][1]['images']['front'];
    expect($files->row($secretary, $id, 2, $check->public_id, 'front', $hash)->sha256)->toBe($hash);
    ccDenied(ContractError::Scope, static fn() => $files->row($secretary, $id, 2, $check->public_id, 'back', $hash));
    ccDenied(ContractError::Scope, static fn() => $files->row(
        $secretary,
        $id,
        2,
        $check->public_id,
        'front',
        str_repeat('0', 64),
    ));
});

it('publishes typed cumulative amendments while the paper handover advances independently', function (): void {
    [$admin, $collector, $secretary, $location, $purpose] = ccSetup();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose));
    $batch = ccBatch($collector, $location);
    $id = $batch->public_id;
    new BatchTransitions()->add($collector, $id, 1, $check->public_id, 1);
    $publication = resolve(BatchPublication::class);
    $publication->prepare($collector, $id, 2, ccKey(), ccRender(...));
    $original = $publication->submit(
        $collector,
        $id,
        HandoverInput::from([
            'expected_revision' => 3,
            'selected_revision' => 1,
            'confirmation' => true,
        ], initial: true),
        ccKey(),
    );
    $input = AmendmentInput::from([
        'expected_base_revision' => 1,
        'reason' => 'Fictional recording error',
        'deltas' => [
            [
                'check_public_id' => $check->public_id,
                'field' => 'notes',
                'before' => null,
                'after' => 'Fictional correction',
            ],
            ['check_public_id' => $check->public_id, 'field' => 'amount_cents', 'before' => 2345, 'after' => 2200],
        ],
    ]);
    ccDenied(ContractError::Capability, static fn() => $publication->amend(
        $collector,
        $id,
        $input,
        ccKey(),
        ccRender(...),
    ));
    $key = ccKey();
    $amended = $publication->amend($admin, $id, $input, $key, ccRender(...));
    expect($amended)
        ->toBe($publication->amend(
            $admin,
            $id,
            $input,
            $key,
            static fn() => throw new LogicException('Replay rendered'),
        ))
        ->and($amended['effective_revision'])
        ->toBe(1)
        ->and(array_column($amended['manifest']['amendments'], 'field'))
        ->toBe(['amount_cents', 'notes'])
        ->and($amended['manifest']['rows'][0]['divergence']['amount'])
        ->toBeTrue()
        ->and(new CanonicalDocument($amended['manifest']['rows'][0]['evidence'])->bytes)
        ->toBe(new CanonicalDocument($original['manifest']['rows'][0]['evidence'])->bytes)
        ->and($check->refresh()->amount_cents)
        ->toBe(2345)
        ->and($batch->refresh()->revision)
        ->toBe(4);
    $conflict = ccDenied(ContractError::ReportRevision, static fn() => $publication->amend(
        $admin,
        $id,
        $input,
        ccKey(),
        ccRender(...),
    ));
    expect($conflict->snapshot['latest_published_revision'])->toBe(2);
    $amended3 = $publication->amend(
        $admin,
        $id,
        AmendmentInput::from([
            'expected_base_revision' => 2,
            'reason' => 'Fictional second correction',
            'deltas' => [[
                'check_public_id' => $check->public_id,
                'field' => 'notes',
                'before' => 'Fictional correction',
                'after' => null,
            ]],
        ]),
        ccKey(),
        ccRender(...),
    );
    expect($amended3['manifest']['amendments'])->toHaveCount(3);
    $files = new FileAccess();
    expect($files->secretary($secretary, $id)['report']['report_revision'])
        ->toBe(1)
        ->and($files->secretary($secretary, $id, 3)['report']['handover'])
        ->toBeNull();
    $paper = HandoverInput::from(['selected_revision' => 3, 'confirmation' => true]);
    ccDenied(ContractError::Capability, static fn() => $publication->handover($admin, $id, 3, $paper, ccKey()));
    ccDenied(ContractError::Capability, static fn() => $publication->handover($secretary, $id, 3, $paper, ccKey()));
    $handed = $publication->handover($collector, $id, 3, $paper, ccKey());
    expect($handed['effective_revision'])
        ->toBe(3)
        ->and($files->secretary($secretary, $id)['report']['report_revision'])
        ->toBe(3);
    ccDenied(ContractError::ReportRevision, static fn() => $publication->handover(
        $collector,
        $id,
        2,
        HandoverInput::from(['selected_revision' => 2, 'confirmation' => true]),
        ccKey(),
    ));
});

it('rolls back a losing report candidate and removes only its unreferenced PDF', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose));
    $batch = ccBatch($collector, $location);
    $batches = new BatchTransitions();
    $batches->add($collector, $batch->public_id, 1, $check->public_id, 1);
    $publication = resolve(BatchPublication::class);
    $render = static function (CanonicalDocument $document, string $path) use ($collector, $batch, $batches): void {
        ccRender($document, $path);
        $batches->edit($collector, $batch->public_id, 2, BatchInput::from([
            'title' => 'Fictional intervening title',
            'report_heading' => 'Fictional report',
            'notes' => null,
        ], create: false));
    };
    $key = ccKey();
    ccDenied(ContractError::StaleRevision, static fn() => $publication->prepare(
        $collector,
        $batch->public_id,
        2,
        $key,
        $render,
    ));
    expect(DB::table('batch_reports')->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
    $current = ccDenied(ContractError::StaleRevision, static fn() => $publication->prepare(
        $collector,
        $batch->public_id,
        2,
        $key,
        $render,
    ));
    expect($current->snapshot['batch']['title'])->toBe('Fictional intervening title');
    $prepared = $publication->prepare($collector, $batch->public_id, 3, ccKey(), ccRender(...));
    expect($prepared['batch']['reports'])->toHaveCount(1)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('purges only expired drafts and keeps shared paths, young orphans, and live lease attempts', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $member->photo($token, $draft['public_id'], Locale::English, 2, PhotoSide::Front, ccImage());
    $path = DB::table('check_images')->value('path');
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose, '000001'), ['front' => ccImage()]);
    $private = DB::table('check_images')->where('check_id', $check->id)->value('path');
    DB::table('check_images')->where('check_id', $check->id)->update(['path' => $path]);
    [$younger, , $live] = ccDraft($location, $purpose, '000009');
    $lease = str_repeat('a', 64);
    $prefix = substr(hash('sha256', $lease), 0, 16);
    $good = 'pdf/' . $prefix . '-fictional/report.pdf';
    $old = 'pdf/fictional-orphan/report.pdf';
    $young = 'images/fictional-young/photo.jpg';
    foreach ([$good, $old, $young] as $file) {
        Storage::disk('local')->put($file, 'Fictional private data');
    }
    touch(Storage::disk('local')->path($good), now()->subHours(25)->getTimestamp());
    touch(Storage::disk('local')->path($old), now()->subHours(25)->getTimestamp());
    $now = now()->getTimestamp();
    DB::table('idempotency_keys')->insert([
        'principal_type' => 'staff',
        'principal_id' => $collector->public_id,
        'action' => 'batch.prepare',
        'resource_public_id' => (string) Str::ulid(),
        'scope_version' => 0,
        'key' => ccKey(),
        'request_fingerprint' => hash('sha256', '{}'),
        'created_at' => $now,
        'locked_until' => $now + 120,
        'expires_at' => $now + 86400,
        'owner_token' => $lease,
    ]);
    DB::table('member_grants')
        ->where('token_hash', hash('sha256', $token))
        ->update(['expires_at' => '2026-01-01 00:00:00']);
    $activeRender = 'pdf/fictional-active/report.pdf';
    Storage::disk('local')->put($activeRender, 'Fictional private render');
    touch(Storage::disk('local')->path($activeRender), now()->subHours(25)->getTimestamp());
    RenderActivity::run(Storage::disk('local')->path($activeRender), static function () use ($activeRender): void {
        DraftPurge::run();
        Storage::disk('local')->assertExists($activeRender);
    });
    DraftPurge::run();
    expect(Check::query()->where('public_id', $draft['public_id'])->exists())
        ->toBeFalse()
        ->and(Check::query()->where('public_id', $live['public_id'])->exists())
        ->toBeTrue()
        ->and(Check::query()->where('public_id', $check->public_id)->exists())
        ->toBeTrue();
    Storage::disk('local')->assertExists([$path, $good, $young, $private])->assertMissing([$old, $activeRender]);
});

it('edits staff purpose on an authorized draft and stages later purpose changes without rewriting evidence', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $correction = new CheckCorrections();
    $id = $draft['public_id'];
    $check = $correction->editPurpose($collector, $id, 2, ['kind' => 'custom', 'label' => 'Fictional custom purpose']);
    expect($check->custom_purpose)->toBe('Fictional custom purpose');
    $review = $member->review($token, $id, Locale::English, 3);
    expect($review['payload']['purpose_label_zh'])->toBe('Fictional custom purpose');
    $member->submit($token, $id, Locale::English, ccKey(), ccSignature(3, $review['review_digest']));
    expect(static fn() => $correction->editPurpose($collector, $id, 4, [
        'kind' => 'category',
        'purpose_category_id' => $purpose['public_id'],
    ]))->toThrow(\Illuminate\Validation\ValidationException::class);
    $check = $correction->editPurpose(
        $collector,
        $id,
        4,
        [
            'kind' => 'category',
            'purpose_category_id' => $purpose['public_id'],
        ],
        'Fictional purpose correction',
    );
    expect($check->custom_purpose)
        ->toBe('Fictional custom purpose')
        ->and(CheckVersions::values(CheckVersions::pending($check))['purpose_category_id'])
        ->toBe($purpose['public_id'])
        ->and(CheckEvidence::ownEvidence($check)->review_digest)
        ->toBe($review['review_digest']);
    expect(static fn() => $check->setAttribute('status', 'accepted'))->toThrow(LogicException::class);
});

it('removes open members and holds accepted members without a double batch revision bump', function (): void {
    [, $collector, , $location, $purpose] = ccSetup();
    $check = new QuickEntry()->quickEntry($collector, ccQuick($location, $purpose));
    $batches = new BatchTransitions();
    $batch = ccBatch($collector, $location);
    ccDenied(ContractError::Transition, static fn() => $batches->remove(
        $collector,
        $batch->public_id,
        1,
        $check->public_id,
        1,
    ));
    $batches->add($collector, $batch->public_id, 1, $check->public_id, 1);
    $removed = $batches->remove($collector, $batch->public_id, 2, $check->public_id, 2);
    expect($removed->revision)->toBe(3)->and($check->refresh()->batch_id)->toBeNull();
    $batches->add($collector, $batch->public_id, 3, $check->public_id, 3);
    $held = new CheckTransitions()->transition($collector, $check->public_id, 4, [
        'action' => 'hold',
        'reason' => 'Fictional review',
    ]);
    expect($held->status)
        ->toBe(CheckStatus::OnHold)
        ->and($held->revision)
        ->toBe(5)
        ->and($batch->refresh()->revision)
        ->toBe(5);
});

it('rotates out derived receipt credentials and hides malformed replay submissions', function (): void {
    [, , , $location, $purpose] = ccSetup();
    [$member, $token, $draft] = ccDraft($location, $purpose);
    $id = $draft['public_id'];
    $review = $member->review($token, $id, Locale::Chinese, 2);
    $key = ccKey();
    $input = ccSignature(2, $review['review_digest']);
    expect(static fn() => $member->submit($token, $id, Locale::Chinese, null, $input))
        ->toThrow(ValidationException::class);
    $receipt = $member->submit($token, $id, Locale::Chinese, $key, $input);
    ccDenied(ContractError::Scope, static fn() => $member->submit($token, $id, Locale::Chinese, null, $input));
    ccDenied(ContractError::Scope, static fn() => $member->submit(
        $receipt['credential']->token(),
        $id,
        Locale::Chinese,
        'invalid-key',
        $input,
    ));
    ccDenied(ContractError::Scope, static fn() => $member->submit(
        $receipt['credential']->token(),
        $id,
        Locale::Chinese,
        $key,
        '{',
    ));
    config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
    ccDenied(ContractError::Scope, static fn() => $member->receipt($receipt['credential']->token(), Locale::Chinese));
    ccDenied(ContractError::Scope, static fn() => $member->submit(
        $receipt['credential']->token(),
        $id,
        Locale::Chinese,
        $key,
        $input,
    ));
});
