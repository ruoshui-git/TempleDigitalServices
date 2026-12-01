<?php

namespace Tests\Feature;

use App\CheckCollect\Data\BatchInput;
use App\CheckCollect\Data\CanonicalDocument;
use App\CheckCollect\Data\HandoverInput;
use App\CheckCollect\Data\MemberSubmit;
use App\CheckCollect\Services\BatchPublication;
use App\CheckCollect\Services\BatchTransitions;
use App\CheckCollect\Services\Catalog;
use App\CheckCollect\Services\MemberWorkflow;
use App\Enums\StaffRole;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Integration\FileBackedSqliteTestCase;

// The public test methods cover separate HTTP workflows.
// @mago-expect lint:too-many-methods
final class CollectorWorkflowTest extends FileBackedSqliteTestCase
{
    private const string ROOT = '/collector/checks';

    private User $collector;
    private User $admin;
    private string $location;
    private string $purpose;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tds.member_origins' => 'https://localhost']);
        Storage::fake('local');
        $this->collector = User::factory()->create(['role' => StaffRole::Collector]);
        $this->admin = User::factory()->create(['role' => StaffRole::Admin]);
        $catalog = new Catalog();
        $this->location = (string) $catalog->location($this->admin, [
            'name' => 'Fictional counter',
            'active' => true,
            'required' => ['front' => false, 'back' => false],
        ])['public_id'];
        $this->purpose = (string) $catalog->purpose($this->admin, [
            'name_zh' => '演示用途',
            'name_en' => 'Sample purpose',
            'sort' => 0,
            'active' => true,
        ])['public_id'];
    }

    public function test_verified_role_boundaries_and_dashboard(): void
    {
        $this->get(self::ROOT)->assertRedirect(route('login'));
        $this->get(self::ROOT . '/' . Str::ulid())->assertUnauthorized()->assertJsonPath('error.code', 'E-AUTH');
        $this->postJson(self::ROOT, $this->entry())->assertUnauthorized()->assertJsonPath('error.code', 'E-AUTH');
        $this->actingAs(User::factory()->unverified()->create(['role' => StaffRole::Collector]));
        $this->get(self::ROOT . '/new')->assertRedirect(route('verification.notice'));
        $this->postJson(self::ROOT, $this->entry())->assertUnauthorized();
        $this->actingAs($this->collector);
        $check = $this->postJson(self::ROOT, $this->entry())->assertCreated();
        $id = $check->json('public_id');
        $this->get('/dashboard')->assertInertia(
            static fn(Assert $page) => $page->component('Collector/Home')->where('admin', false),
        );
        $this->get(self::ROOT . '/new')->assertInertia(fn(Assert $page) => $page
            ->component('Collector/QuickEntry')
            ->where('purposes.0.public_id', $this->purpose)
            ->where('locations.0.public_id', $this->location));
        $this->get('/admin/purposes')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => StaffRole::Secretary]));
        $this->get('/dashboard?verified=1')->assertInertia(
            static fn(Assert $page) => $page->component('Secretary/Index')->where('total', 0),
        );
        $this->get(self::ROOT)->assertForbidden();
        $this->get(self::ROOT . '/new')->assertForbidden();
        $this->get(self::ROOT . '/' . $id)->assertForbidden();
        $this
            ->postJson(self::ROOT . '/' . $id . '/transition', ['expected_revision' => 99, 'action' => 'accept'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'E-CAPABILITY')
            ->assertJsonMissingPath('error.snapshot');
        $this->getJson(self::ROOT . '/' . $id . '/files/acknowledgment?version=1')->assertNotFound();
        $this
            ->actingAs($this->admin)
            ->get('/dashboard')
            ->assertInertia(static fn(Assert $page) => $page->component('Collector/Home')->where('admin', true));
        $this->getJson(self::ROOT . '/' . $id)->assertOk();
    }

    public function test_workspace_searches_literal_unicode_and_sorts_by_natural_number(): void
    {
        $this->actingAs($this->collector);
        foreach (['10' => 'Other payer', '00002' => 'Fictional Émilie_%', '0000' => null] as $number => $payer) {
            $entry = $this->entry((string) $number);
            $entry['values']['payer_name'] = $payer;
            $this->postJson(self::ROOT, $entry)->assertCreated();
        }
        $slug = (string) DB::table('locations')->where('public_id', $this->location)->value('slug');
        new MemberWorkflow()->start($slug, Locale::Chinese);
        $this->get(self::ROOT)->assertInertia(
            static fn(Assert $page) => $page
                ->component('Collector/Workspace')
                ->where('total', 4)
                ->where('items.0.check_number', '0000')
                ->where('items.1.check_number', '00002')
                ->where('items.2.check_number', '10')
                ->where('items.3.check_number', null)
                ->where('counters.awaiting_physical', 3)
                ->where('counters.staff_created', 3)
                ->missing('items.0.id'),
        );
        $query = http_build_query([
            'page' => 1,
            'per_page' => 1,
            'sort' => '-check_number',
            'filter' => ['q' => 'éMILIE_%', 'amount_min' => '2345', 'amount_max' => '2345', 'status' => 'submitted'],
        ]);
        $this->get(self::ROOT . '?' . $query)->assertInertia(
            static fn(Assert $page) => $page
                ->where('total', 1)
                ->where('items.0.check_number', '00002')
                ->where('counters.awaiting_physical', 3),
        );
        $this->get(self::ROOT . '?sort=-check_number')->assertInertia(
            static fn(Assert $page) => $page->where('items.0.check_number', '10')->where('items.3.check_number', null),
        );
        foreach (['filter[unknown]=1', 'sort=id', 'per_page=101', 'filter[possible_duplicate]=1'] as $query) {
            $this->get(self::ROOT . '?' . $query)->assertUnprocessable();
        }
    }

    public function test_custody_verification_acceptance_stale_and_return_are_guarded(): void
    {
        $result = $this->actingAs($this->collector)->postJson(self::ROOT, $this->entry())->assertCreated();
        $path = self::ROOT . '/' . $result->json('public_id');
        $this
            ->postJson($path . '/verification', [
                'expected_revision' => 1,
                'verification' => 'verified',
                'note' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $this->postJson($path . '/transition', ['expected_revision' => 1, 'action' => 'accept'])->assertConflict();
        $this
            ->postJson($path . '/custody', ['expected_revision' => 1, 'action' => 'receive'])
            ->assertOk()
            ->assertJsonPath('custody', 'received')
            ->assertJsonPath('status', 'submitted')
            ->assertJsonPath('revision', 2);
        $this
            ->postJson($path . '/custody', ['expected_revision' => 1, 'action' => 'receive'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION')
            ->assertJsonPath('error.snapshot.revision', 2);
        $this
            ->postJson($path . '/custody', ['expected_revision' => 2, 'action' => 'receive'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $this->postJson($path . '/verification', [
            'expected_revision' => 2,
            'verification' => 'discrepancy',
            'note' => null,
        ])->assertUnprocessable();
        $this
            ->postJson($path . '/verification', [
                'expected_revision' => 2,
                'verification' => 'discrepancy',
                'note' => 'Fictional discrepancy',
            ])
            ->assertOk()
            ->assertJsonPath('verification_note', 'Fictional discrepancy');
        $this
            ->postJson($path . '/verification', [
                'expected_revision' => 3,
                'verification' => 'verified',
                'note' => null,
            ])
            ->assertOk()
            ->assertJsonPath('verification_note', null);
        $this
            ->postJson($path . '/transition', ['expected_revision' => 4, 'action' => 'accept'])
            ->assertOk()
            ->assertJsonPath('status', 'accepted')
            ->assertJsonPath('accepted_by', strtoupper($this->collector->public_id));
        $this->postJson($path . '/transition', [
            'expected_revision' => 5,
            'action' => 'return',
            'reason' => 'Fictional',
        ])->assertConflict();
        $this
            ->postJson($path . '/transition', [
                'expected_revision' => 5,
                'action' => 'hold',
                'reason' => 'Fictional hold',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'on_hold');
        $this->postJson($path . '/transition', [
            'expected_revision' => 6,
            'action' => 'cancel',
            'reason' => 'Fictional',
        ])->assertConflict();
        $this
            ->postJson($path . '/transition', [
                'expected_revision' => 6,
                'action' => 'return',
                'reason' => 'Fictional return',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'returned')
            ->assertJsonPath('custody', 'returned_to_member');
        $this
            ->getJson($path . '?sort=seq&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('history.items.0.seq', 2);
        $this
            ->getJson($path . '?sort=-seq&per_page=1')
            ->assertOk()
            ->assertJsonPath('history.items.0.reason', 'Fictional return')
            ->assertJsonMissingPath('history.items.0.id');
        $this->getJson($path . '?filter[status]=submitted')->assertUnprocessable();
        $this->assertDatabaseMissing('audit_events', ['reason' => 'Fictional return']);
    }

    public function test_registration_reference_search_preserves_collisions_and_other_filters(): void
    {
        $this->actingAs($this->collector);
        $ids = ['01K000000000000000abcd5678', '01K000000000000001abcd5678', '01K000000000000002abcd5679'];
        foreach ($ids as $index => $id) {
            $check = $this
                ->postJson(self::ROOT, $this->entry('00' . ($index + 1)))
                ->assertCreated()
                ->json('public_id');
            DB::table('checks')
                ->where('public_id', $check)
                ->update(['public_id' => strtoupper($id)]);
        }
        foreach (['aBcD-5678', 'abcd5678'] as $reference) {
            $this->get(self::ROOT . '?' . http_build_query(['filter' => ['q' => $reference]]))->assertInertia(
                static fn(Assert $page) => $page
                    ->where('total', 2)
                    ->where('items.0.public_id', strtoupper($ids[0]))
                    ->where('items.1.public_id', strtoupper($ids[1])),
            );
        }
        $this->get(self::ROOT . '?filter[q]=ABCD-5678&filter[status]=accepted')->assertInertia(
            static fn(Assert $page) => $page->where('total', 0),
        );
    }

    public function test_collector_entry_mutation_rejects_missing_and_invalid_csrf_tokens_as_json(): void
    {
        $this->app->detectEnvironment(static fn(): string => 'local');
        $this->actingAs($this->collector)->withSession(['_token' => 'fictional-csrf-session']);
        foreach ([[], ['X-CSRF-TOKEN' => 'invalid-csrf-token']] as $headers) {
            $this
                ->postJson(self::ROOT, $this->entry(), $headers)
                ->assertStatus(419)
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertExactJson(['error' => ['code' => 'E-CSRF', 'message' => '请刷新页面后重试。']]);
        }
        $this->assertDatabaseCount('checks', 0);
        $this->postJson(self::ROOT, $this->entry(), ['X-CSRF-TOKEN' => 'fictional-csrf-session'])->assertCreated();
    }

    public function test_staged_edits_promote_with_attestation_and_keep_historical_slots(): void
    {
        $this->actingAs($this->collector);
        $result = $this
            ->post(
                self::ROOT,
                [
                    'data' => json_encode($this->entry(), JSON_THROW_ON_ERROR),
                    'front' => self::photo('front 1'),
                    'back' => self::photo('back 1'),
                ],
                ['Content-Type' => 'multipart/form-data'],
            )
            ->assertCreated()
            ->assertJsonPath('versions.0.evidence.type', 'staff_attestation');
        $path = self::ROOT . '/' . $result->json('public_id');
        $front = $result->json('versions.0.photos.front.sha256');
        $back = $result->json('versions.0.photos.back.sha256');
        $digest = $result->json('versions.0.evidence.review_digest');
        $this->assertSame($digest, hash(
            'sha256',
            (string) $this
                ->get($path . '/files/acknowledgment?version=1')
                ->assertOk()
                ->getContent(),
        ));
        $this
            ->get($path . '/files/front?version=1&hash=' . $front, ['Range' => 'bytes=0-3'])
            ->assertStatus(206)
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'attachment; filename="front.jpg"')
            ->assertHeader('Content-Length', '4');
        $this->get($path . '/files/back?version=1&hash=' . $back)->assertOk();
        $this->get($path . '/files/back?version=1&hash=' . $front, ['Range' => 'bytes=0-2'])->assertNotFound();
        $this->get($path . '/files/front?version=1&hash=' . $front, [
            'If-None-Match' => '"' . $front . '"',
        ])->assertStatus(304);
        $this->get($path . '/files/back?version=1&hash=' . $front, [
            'If-None-Match' => '"' . $front . '"',
        ])->assertNotFound();
        $this->get($path . '/files/signature?version=1')->assertNotFound();
        $this->get($path . '/files/front?version=1', ['Range' => 'bytes=999999-'])->assertStatus(416);
        $this->get($path . '/files/front?version=2')->assertNotFound();
        $this->get($path . '/files/front')->assertUnprocessable();
        $this->postJson($path . '/versions', [
            'expected_revision' => 1,
            'action' => 'stage',
            'changes' => ['amount' => '50'],
        ])->assertConflict();
        $purpose = ['kind' => 'custom', 'label' => 'Fictional special purpose'];
        $this->patchJson($path . '/purpose', [
            'expected_revision' => 1,
            'purpose' => $purpose,
            'reason' => null,
        ])->assertUnprocessable();
        $this
            ->patchJson($path . '/purpose', [
                'expected_revision' => 1,
                'purpose' => $purpose,
                'reason' => 'Fictional change',
            ])
            ->assertOk()
            ->assertJsonPath('versions.0.status', 'pending')
            ->assertJsonPath('versions.0.values.custom_purpose', $purpose['label']);
        $this
            ->post(
                $path . '/images/front',
                ['expected_revision' => '2', 'image' => self::photo('front 2')],
                ['Content-Type' => 'multipart/form-data'],
            )
            ->assertOk()
            ->assertJsonPath('versions.1.photos.front.sha256', $front);
        $this
            ->post(
                $path . '/images/back',
                [
                    'expected_revision' => '3',
                    'image' => UploadedFile::fake()->createWithContent('invalid.jpg', 'invalid'),
                ],
                ['Content-Type' => 'multipart/form-data'],
            )
            ->assertStatus(415)
            ->assertJsonPath('error.code', 'E-IMG-FORMAT');
        $this
            ->postJson($path . '/versions', [
                'expected_revision' => 3,
                'action' => 'stage',
                'changes' => ['amount' => '50.01'],
            ])
            ->assertOk()
            ->assertJsonPath('versions.0.values.amount_cents', 5001);
        $notes = [
            'expected_revision' => 4,
            'contact' => null,
            'notes' => null,
            'staff_notes' => 'Fictional staff note',
        ];
        $this
            ->patchJson($path . '/notes', $notes)
            ->assertOk()
            ->assertJsonPath('versions.0.values.staff_notes', $notes['staff_notes']);
        $this->postJson($path . '/versions', [
            'expected_revision' => 5,
            'action' => 'promote',
            'attestation' => ['intent' => false],
        ])->assertUnprocessable();
        $this
            ->postJson($path . '/versions', [
                'expected_revision' => 5,
                'action' => 'promote',
                'attestation' => ['intent' => true],
            ])
            ->assertOk()
            ->assertJsonPath('status', 'submitted')
            ->assertJsonPath('versions.0.status', 'current')
            ->assertJsonPath('versions.1.status', 'superseded')
            ->assertJsonPath('versions.1.evidence.review_digest', $digest);
        $this->get($path . '/files/front?version=1')->assertNotFound();
        $this->get($path . '/files/front?version=1&hash=' . $front)->assertOk();
        $this->get($path . '/files/acknowledgment?version=1&hash=' . $digest)->assertOk();
        $this->assertDatabaseCount('purpose_categories', 1);
    }

    public function test_duplicate_replacement_and_grants_are_scoped_to_eligible_checks(): void
    {
        $staffOrigin = 'https://127.0.0.1';
        $memberOrigin = 'http://member-lan.example.test:9120';
        config([
            'tds.demo' => true,
            'tds.member_origin' => $memberOrigin,
            'tds.member_origins' => "$staffOrigin,http://127.0.0.1,$memberOrigin",
        ]);
        $this->actingAs($this->collector);
        $entry = $this->entry();
        $entry['custody'] = 'received';
        $entry['verification'] = ['verification' => 'verified', 'note' => null];
        $original = $this->postJson(self::ROOT, $entry)->assertCreated()->json('public_id');
        $duplicate = $this
            ->postJson(self::ROOT, $entry)
            ->assertCreated()
            ->assertJsonPath('possible_duplicate_of_id', $original)
            ->json('public_id');
        $path = self::ROOT . '/' . $duplicate;
        $this
            ->postJson($path . '/transition', ['expected_revision' => 1, 'action' => 'accept'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-DUPLICATE');
        $this->postJson($path . '/duplicate/dismiss', [
            'expected_revision' => 1,
            'reason' => '',
        ])->assertUnprocessable();
        $this
            ->postJson($path . '/duplicate/dismiss', ['expected_revision' => 1, 'reason' => 'Fictional confirmation'])
            ->assertOk()
            ->assertJsonPath('duplicate_dismissed', true);
        $this->postJson($path . '/duplicate/dismiss', [
            'expected_revision' => 2,
            'reason' => 'Fictional confirmation',
        ])->assertConflict();
        $this->postJson($path . '/grants', [
            'expected_revision' => 2,
            'kind' => 'replacement',
            'reason' => 'Fictional',
        ])->assertConflict();
        $this->postJson($path . '/transition', [
            'expected_revision' => 2,
            'action' => 'require_replacement',
            'reason' => 'Fictional replacement',
        ])->assertOk();
        $grant = $this
            ->postJson($staffOrigin . $path . '/grants', [
                'expected_revision' => 3,
                'kind' => 'replacement',
                'reason' => 'Fictional link',
            ])
            ->assertCreated()
            ->assertJsonPath('revision', 4)
            ->assertJsonStructure(['url', 'expires_at', 'revision'])
            ->assertHeader('X-TDS-Grant-QR');
        $this->assertStringStartsWith($memberOrigin . '/s/c/', $grant->json('url'));
        $this->assertSame(['url', 'expires_at', 'revision'], array_keys($grant->json()));
        $entry['replaces_check_id'] = $duplicate;
        $entry['values']['check_number'] = '982';
        $entry['accept'] = true;
        $this->postJson(self::ROOT, $entry)->assertConflict()->assertJsonPath('error.code', 'E-SUCCESSOR');
        $entry['accept'] = false;
        $this->postJson(self::ROOT, $entry)->assertCreated()->assertJsonPath('replaces_check_id', $duplicate);
        $this->postJson(self::ROOT, $entry)->assertConflict()->assertJsonPath('error.code', 'E-SUCCESSOR');
        $this->postJson($path . '/transition', [
            'expected_revision' => 4,
            'action' => 'return',
            'reason' => 'Fictional return',
        ])->assertOk();
        $other = self::ROOT . '/' . $original;
        $this->postJson($other . '/transition', [
            'expected_revision' => 1,
            'action' => 'require_correction',
            'reason' => 'Fictional',
            'fields' => [],
        ])->assertUnprocessable();
        $this
            ->postJson($other . '/transition', [
                'expected_revision' => 1,
                'action' => 'require_correction',
                'reason' => 'Fictional',
                'fields' => ['amount'],
            ])
            ->assertOk()
            ->assertJsonPath('history.items.0.affected_fields', ['amount']);
        $correction = ['expected_revision' => 2, 'kind' => 'correction', 'reason' => 'Fictional'];
        config(['tds.member_origin' => $memberOrigin . '0']);
        $this
            ->postJson($staffOrigin . $other . '/grants', $correction)
            ->assertInternalServerError()
            ->assertJsonPath('error.code', 'E-UNEXPECTED');
        $this->assertDatabaseCount('member_grants', 1);
        config(['tds.member_origin' => $memberOrigin]);
        $grant = $this
            ->postJson($staffOrigin . $other . '/grants', $correction)
            ->assertCreated()
            ->assertJsonPath('revision', 3);
        $this->assertStringStartsWith($memberOrigin . '/s/c/', $grant->json('url'));
        $draft = $this->postJson(self::ROOT, $this->entry('071'))->assertCreated()->json('public_id');
        $this
            ->postJson(self::ROOT . '/' . $draft . '/transition', [
                'expected_revision' => 1,
                'action' => 'cancel',
                'reason' => 'Fictional cancellation',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');
        $this->patchJson(self::ROOT . '/' . $draft . '/notes', [
            'expected_revision' => 2,
            'contact' => null,
            'notes' => null,
            'staff_notes' => null,
        ])->assertConflict();
    }

    public function test_quick_entry_validates_payload_and_rejects_missing_required_photos_atomically(): void
    {
        $this->actingAs($this->collector);
        DB::table('locations')->where('public_id', $this->location)->update(['front_required' => true]);
        $this
            ->postJson(self::ROOT, $this->entry())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-ATTACHMENT-REQUIRED');
        $this->postJson(self::ROOT, [...$this->entry(), 'attestation' => ['intent' => false]])->assertUnprocessable();
        $this->postJson(self::ROOT, [...$this->entry(), 'unknown' => true])->assertUnprocessable();
        $this
            ->call(
                'POST',
                self::ROOT,
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                '{"attestation":true,"attestation":false}',
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
        $this->post(
            self::ROOT,
            ['data' => '{}', 'signature' => self::photo('unexpected')],
            ['Content-Type' => 'multipart/form-data'],
        )->assertUnprocessable();
        $this->assertDatabaseCount('checks', 0);
        $this->assertDatabaseCount('evidence', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_member_signature_remains_history_and_submitted_batch_denies_direct_file_access(): void
    {
        $member = new MemberWorkflow();
        $slug = (string) DB::table('locations')->where('public_id', $this->location)->value('slug');
        $created = $member->start($slug, Locale::Chinese);
        $id = $created['draft']['public_id'];
        $cookie = $created['credential']->token();
        $values = $this->entry('00365')['values'];
        $draft = $member->edit($cookie, $id, Locale::Chinese, 1, [
            'member_name' => $values['member_name'],
            'check_number' => $values['check_number'],
            'check_date' => $values['check_date'],
            'amount' => $values['amount'],
            'purpose_category_id' => $this->purpose,
        ]);
        $review = $member->review($cookie, $id, Locale::Chinese, $draft['revision']);
        $signature = imagecreatetruecolor(48, 48);
        self::assertNotFalse($signature);
        imagefill($signature, 0, 0, 0xFF_FFFF);
        imageline($signature, 3, 7, 41, 22, 0);
        ob_start();
        imagepng($signature);
        $bytes = (string) ob_get_clean();
        $member->submit($cookie, $id, Locale::Chinese, (string) Str::ulid(), MemberSubmit::from([
            'expected_revision' => $draft['revision'],
            'review_digest' => $review['review_digest'],
            'signature_png' => base64_encode($bytes),
            'intent' => true,
        ]));

        $path = self::ROOT . '/' . $id;
        $signatureHash = hash('sha256', $bytes);
        $download = $path . '/files/signature?version=1&hash=' . $signatureHash;
        $revision = $this
            ->actingAs($this->collector)
            ->getJson($path)
            ->assertJsonPath('versions.0.evidence.type', 'member_ack')
            ->json('revision');
        $this->get($download)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($bytes);
        $this->get($path . '/files/acknowledgment?version=1&hash=' . $signatureHash)->assertNotFound();
        $this->postJson($path . '/custody', ['expected_revision' => $revision++, 'action' => 'receive'])->assertOk();
        $this->postJson($path . '/verification', [
            'expected_revision' => $revision++,
            'verification' => 'verified',
            'note' => null,
        ])->assertOk();
        $this->postJson($path . '/transition', ['expected_revision' => $revision++, 'action' => 'accept'])->assertOk();
        $batches = new BatchTransitions();
        $batch = $batches->create($this->collector, BatchInput::from([
            'title' => 'Fictional handover',
            'report_heading' => 'Fictional report',
            'notes' => null,
            'location_public_id' => $this->location,
        ]));
        $batches->add($this->collector, $batch->public_id, 1, $id, $revision++);
        $publication = resolve(BatchPublication::class);
        $publication->prepare($this->collector, $batch->public_id, 2, (string) Str::ulid(), static function (
            CanonicalDocument $manifest,
            string $file,
        ): void {
            file_put_contents($file, '%PDF-1.7' . "\n" . $manifest->sha256);
        });
        $this->get($download)->assertOk();
        $this
            ->postJson($path . '/transition', [
                'expected_revision' => $revision,
                'action' => 'hold',
                'reason' => 'Fictional',
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-BATCH-FROZEN');
        $publication->submit(
            $this->collector,
            $batch->public_id,
            HandoverInput::from([
                'expected_revision' => 3,
                'selected_revision' => 1,
                'confirmation' => true,
            ], initial: true),
            (string) Str::ulid(),
        );
        $this
            ->actingAs($this->admin)
            ->get($download, [
                'If-None-Match' => '"' . $signatureHash . '"',
                'Range' => 'bytes=0-2',
            ])
            ->assertNotFound();
        $this->getJson($path)->assertOk()->assertJsonPath('actions', []);
    }

    public function test_admin_maintains_purposes_and_locations_using_redirect_forms(): void
    {
        $purpose = ['name_zh' => '测试用途', 'name_en' => 'Sample event', 'sort' => 2, 'active' => true];
        $location = ['name' => 'Sample box', 'active' => true, 'required' => ['front' => true, 'back' => false]];
        $this->actingAs($this->collector)->postJson('/admin/purposes', $purpose)->assertForbidden();
        $this->patchJson('/admin/locations/' . $this->location, $location)->assertForbidden();
        $this
            ->actingAs($this->admin)
            ->from('/admin/purposes')
            ->postJson('/admin/purposes', $purpose)
            ->assertRedirect('/admin/purposes')
            ->assertStatus(303);
        $id = DB::table('purpose_categories')->where('name_en', $purpose['name_en'])->value('public_id');
        $this->patchJson('/admin/purposes/' . $id, [...$purpose, 'active' => false])->assertStatus(303);
        $this->get('/admin/purposes?filter[active]=false')->assertInertia(
            static fn(Assert $page) => $page
                ->component('Collector/Catalog')
                ->where('total', 1)
                ->where('items.0.public_id', $id)
                ->missing('items.0.id'),
        );
        $this
            ->from('/admin/locations')
            ->postJson('/admin/locations', $location)
            ->assertRedirect('/admin/locations')
            ->assertStatus(303);
        $locationId = DB::table('locations')->where('name', $location['name'])->value('public_id');
        $slug = DB::table('locations')->where('public_id', $locationId)->value('slug');
        $this->assertMatchesRegularExpression('/^[a-z2-7]{10}$/', $slug);
        $this->patchJson('/admin/locations/' . $locationId, [...$location, 'active' => false])->assertStatus(303);
        $this->get('/admin/locations?filter[active]=false')->assertInertia(
            static fn(Assert $page) => $page
                ->component('Collector/Catalog')
                ->where('total', 1)
                ->where('items.0.slug', $slug)
                ->where('items.0.required.front', true),
        );
        $this->patchJson('/admin/locations/' . Str::ulid(), $location)->assertNotFound();
        $this->postJson('/admin/purposes', [...$purpose, 'sort' => -1])->assertUnprocessable();
        $this->get('/admin/locations?filter[active]=1')->assertUnprocessable();
    }

    /** @return array<string, mixed> */
    private function entry(string $number = '00073'): array
    {
        return [
            'location_public_id' => $this->location,
            'values' => [
                'member_name' => 'Fictional member',
                'payer_name' => null,
                'contact' => null,
                'check_number' => $number,
                'check_date' => '2026-01-01',
                'amount' => '23.45',
                'purpose' => ['kind' => 'category', 'purpose_category_id' => $this->purpose],
                'notes' => null,
                'staff_notes' => null,
            ],
            'custody' => 'not_received',
            'verification' => ['verification' => 'unverified', 'note' => null],
            'accept' => false,
            'replaces_check_id' => null,
            'override' => null,
            'attestation' => ['intent' => true],
        ];
    }

    private static function photo(string $sample): UploadedFile
    {
        $image = imagecreatetruecolor(1000, 900);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, 0xFF_FFFF);
        imagestring($image, 5, 50, 100, 'SAMPLE / VOID ' . $sample, 0);
        imagestring($image, 5, 50, 800, '000000000 000000000000 0000', 0);
        ob_start();
        imagejpeg($image);

        return UploadedFile::fake()->createWithContent('sample.jpg', (string) ob_get_clean());
    }
}
