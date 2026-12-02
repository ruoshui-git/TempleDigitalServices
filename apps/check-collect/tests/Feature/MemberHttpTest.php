<?php

namespace Tests\Feature;

use App\CheckCollect\Services\CheckCorrections;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\MemberWorkflow;
use App\Enums\GrantKind;
use App\Enums\StaffRole;
use App\Http\Member\MemberHttp;
use App\Models\Check;
use App\Models\Location;
use App\Models\MemberGrant;
use App\Models\PurposeCategory;
use App\Models\User;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use SensitiveParameter;
use Tests\Integration\FileBackedSqliteTestCase;

// These scenarios share a file-backed database and private upload fixture setup.
// @mago-expect lint:too-many-methods
final class MemberHttpTest extends FileBackedSqliteTestCase
{
    private const string ORIGIN = 'https://localhost';
    private const string DRAFT_EXPIRY = 'X-TDS-Draft-Expires-At';
    private const array WRITE = ['HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_TDS_CLIENT' => '1'];

    private Location $location;
    private PurposeCategory $purpose;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tds.member_origins' => self::ORIGIN . ',http://localhost']);
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Storage::fake('local');
        $this->location = Location::factory()->create(['front_required' => true, 'back_required' => true]);
        $this->purpose = PurposeCategory::factory()->create(['active' => true]);
    }

    public function test_landing_transport_and_strict_json_boundary(): void
    {
        config(['tds.demo' => false]);
        $path = '/s/' . $this->location->slug;
        $landing = $this
            ->get($path)
            ->assertOk()
            ->assertViewIs('member.app')
            ->assertViewHas('page', [
                'screen' => 'landing',
                'slug' => $this->location->slug,
                'location_name' => $this->location->name,
            ])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
        self::assertSame([], $landing->headers->getCookies());
        $this->get('http://localhost' . $path)->assertStatus(308);
        config(['tds.demo' => true]);
        $this->get('http://localhost' . $path)->assertOk();
        $this->get('http://localhost/s/incorrect-slug')->assertNotFound()->assertViewIs('member.app');
        $this->get('/s/receipt')->assertNotFound();
        $this->get('/s/fix')->assertNotFound();
        $inactive = Location::factory()->create(['active' => false]);
        $this->get('/s/' . $inactive->slug)->assertNotFound();
        $this
            ->requestJson('POST', '/s/' . $inactive->slug . '/drafts')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'E-SCOPE');

        $this
            ->requestJson('POST', $path . '/drafts', headers: ['HTTP_ORIGIN' => 'https://localhost.invalid'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'E-ORIGIN')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
        $this
            ->requestJson('POST', $path . '/drafts', headers: ['HTTP_X_TDS_CLIENT' => '0'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'E-ORIGIN');
        $this
            ->requestJson('POST', $path . '/drafts', headers: ['CONTENT_TYPE' => 'text/plain'])
            ->assertStatus(415)
            ->assertJsonPath('error.code', 'E-MEDIA');
        $this
            ->requestJson('POST', $path . '/drafts', str_repeat(' ', 1_048_577))
            ->assertStatus(413)
            ->assertJsonPath('error.code', 'E-IMG-SIZE')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertDatabaseCount('checks', 0);
        $this->requestJson('POST', $path . '/drafts', '{}' . str_repeat(' ', 1_048_574))->assertCreated();
        foreach (['[]', '{"a":1}', '{"a":1,"\u0061":2}', "{\"x\":\"\xff\"}"] as $invalid) {
            $this
                ->requestJson('POST', $path . '/drafts', $invalid)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('body');
        }

        $started = $this
            ->requestJson('POST', 'http://localhost' . $path . '/drafts', headers: [
                'HTTP_ORIGIN' => 'http://localhost',
            ])
            ->assertCreated()
            ->assertJsonPath('locale', 'zh-CN')
            ->assertJsonPath('photos', ['front' => null, 'back' => null]);
        $cookie = $started->getCookie(MemberHttp::COOKIE, false);
        self::assertNotNull($cookie);
        self::assertNull($cookie->getDomain());
        self::assertSame('/s/', $cookie->getPath());
        self::assertSame('strict', $cookie->getSameSite());
        self::assertTrue($cookie->isHttpOnly());
        self::assertFalse($cookie->isSecure());
        self::assertCount(1, $started->headers->getCookies());
        $expiry = gmdate(DATE_ATOM, $cookie->getExpiresTime());
        $started->assertHeader(self::DRAFT_EXPIRY, $expiry);
        $draftPath = '/s/drafts/' . $started->json('public_id');
        $this->requestJson('GET', $draftPath, token: $cookie->getValue(), headers: [
            'HTTP_ACCEPT_LANGUAGE' => 'en',
        ])->assertOk()->assertHeader(self::DRAFT_EXPIRY, $expiry)->assertJsonPath('locale', 'en');
        $this->requestJson('GET', $draftPath)->assertNotFound()->assertHeaderMissing(self::DRAFT_EXPIRY);
    }

    public function test_demo_http_keeps_staff_login_on_https(): void
    {
        config(['tds.demo' => true]);
        $this
            ->get('http://localhost/login')
            ->assertStatus(308)
            ->assertHeader('Location', self::ORIGIN . '/login')
            ->assertCookieMissing('__Host-tds_cc');
    }

    public function test_photo_authority_and_failed_uploads_preserve_the_exact_slot(): void
    {
        // Exercise the app's multipart limit independently of the test PHP SAPI setting.
        $this->withoutMiddleware(ValidatePostSize::class);
        [$path, $token] = $this->start();
        [$otherPath, $otherToken] = $this->start();
        $this
            ->requestJson('GET', $path, token: $otherToken)
            ->assertNotFound()
            ->assertHeaderMissing(self::DRAFT_EXPIRY)
            ->assertJsonPath('error.code', 'E-SCOPE');
        $this->requestJson('PATCH', $otherPath, '{}', $token)->assertNotFound();
        $this
            ->requestJson('POST', $path . '/review', ['expected_revision' => 1], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('member_name');
        $this
            ->requestJson(
                'PATCH',
                $path,
                ['expected_revision' => 1, 'member_name' => 'Sample', 'custom_purpose' => 'Custom'],
                $token,
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
        $this->completeDetails($path, $token, 1)->assertOk()->assertJsonPath('values.check_number', '00042');
        $this
            ->requestJson('PATCH', $path, ['expected_revision' => 1, 'member_name' => 'Sample'], $token)
            ->assertConflict()
            ->assertJsonPath('error.snapshot.revision', 2);

        $uri = $path . '/images/front';
        $this
            ->upload($uri, $token, 2, UploadedFile::fake()->createWithContent('front.heic', 'not a photo'))
            ->assertStatus(415)
            ->assertJsonPath('error.code', 'E-IMG-FORMAT');
        $this
            ->upload($uri, $token, 2, UploadedFile::fake()->image('short.jpg', 900, 899))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-IMG-RESOLUTION');
        $this
            ->upload($uri, $token, 2, UploadedFile::fake()->image('large.jpg', 900, 900)->size(8193))
            ->assertStatus(413)
            ->assertJsonPath('error.code', 'E-IMG-SIZE');
        $this
            ->upload($uri, $token, 2, UploadedFile::fake()->image('front.jpg', 900, 900), [
                'CONTENT_LENGTH' => (9 * 1_048_576) + 1,
            ])
            ->assertStatus(413)
            ->assertJsonPath('error.code', 'E-IMG-SIZE')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->upload($uri, $otherToken, 2, UploadedFile::fake()->image('front.jpg', 900, 900))->assertNotFound();
        $response = $this
            ->upload($uri, $token, 2, UploadedFile::fake()->image('front.png', 1000, 900), [
                'CONTENT_LENGTH' => 9 * 1_048_576,
            ])
            ->assertCreated()
            ->assertJsonPath('revision', 3)
            ->assertJsonPath('photo.mime', 'image/jpeg');
        $hash = $response->json('photo.sha256');
        $this
            ->upload($uri, $token, 2, UploadedFile::fake()->image('front.jpg', 900, 900))
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');
        $this
            ->upload($uri, $token, 3, UploadedFile::fake()->createWithContent('bad.jpg', 'bad'))
            ->assertStatus(415)
            ->assertJsonPath('error.code', 'E-IMG-FORMAT');
        $this->assertDatabaseCount('check_images', 1);

        $file = $this
            ->requestJson('GET', $uri, token: $token)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline')
            ->assertHeader('ETag', '"' . $hash . '"');
        self::assertSame($hash, hash('sha256', $file->getContent()));
        $this->requestJson('GET', $uri, token: $token, headers: [
            'HTTP_RANGE' => 'bytes=-5',
        ])->assertStatus(206)->assertHeader('Content-Length', '5');
        $this
            ->requestJson('GET', $uri, token: $token, headers: ['HTTP_RANGE' => 'bytes=9999999-, 7777777-'])
            ->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */' . strlen($file->getContent()));
        $this->requestJson('GET', $uri, token: $token, headers: [
            'HTTP_IF_NONE_MATCH' => '"' . $hash . '"',
        ])->assertStatus(304);
        $this
            ->requestJson('GET', $uri, token: $otherToken, headers: [
                'HTTP_IF_NONE_MATCH' => '"' . $hash . '"',
                'HTTP_RANGE' => 'bytes=0-2',
            ])
            ->assertNotFound()
            ->assertHeaderMissing('ETag')
            ->assertHeaderMissing('Content-Range');
        $this->requestJson('GET', $path . '/images/signature', token: $token)->assertNotFound();
        $this
            ->requestJson('POST', $path . '/review', ['expected_revision' => 3], $token)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-ATTACHMENT-REQUIRED');

        for ($revision = 3; $revision <= 7; $revision++) {
            $this->upload($uri, $token, $revision, UploadedFile::fake()->image('front.jpg', 900, 900))->assertCreated();
        }
        $this
            ->upload($uri, $token, 8, UploadedFile::fake()->image('front.jpg', 900, 900))
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'E-IMG-LIMIT');
        $this->assertDatabaseCount('check_images', 6);
    }

    public function test_review_submit_exact_replay_receipt_and_duplicate_check_number(): void
    {
        [$path, $token] = $this->start();
        $this->requestJson('GET', '/s/fix', token: $token)->assertNotFound();
        $payload = $this->prepare($path, $token);
        $submit = $path . '/submit';
        $this
            ->requestJson('POST', $submit, $payload, $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('Idempotency-Key');
        $this->requestJson('POST', $submit, [...$payload, 'intent' => false], $token, [
            'HTTP_IDEMPOTENCY_KEY' => 'test-explicit-intent',
        ])->assertUnprocessable()->assertJsonValidationErrors('intent');
        $this
            ->requestJson('POST', $submit, [...$payload, 'review_digest' => str_repeat('a', 64)], $token, [
                'HTTP_IDEMPOTENCY_KEY' => 'test-wrong-digest-1',
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REVIEW-STALE');
        $this
            ->requestJson('POST', $submit, [...$payload, 'signature_png' => base64_encode('invalid')], $token, [
                'HTTP_IDEMPOTENCY_KEY' => 'test-bad-signature-01',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-SIGNATURE');

        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'test-member-submit-01'];
        $result = $this->requestJson('POST', $submit, $payload, $token, $headers)->assertOk();
        $receipt = $result->getCookie(MemberHttp::COOKIE, false);
        self::assertNotNull($receipt);
        self::assertTrue($receipt->isSecure());
        $id = basename($path);
        $result->assertExactJson(['reference' => $id, 'instructions' => __('check_collect.receipt')]);
        foreach ([$token, $receipt->getValue()] as $credential) {
            $this
                ->requestJson('POST', $submit, $payload, $credential, $headers)
                ->assertOk()
                ->assertJsonPath('reference', $id);
            $this
                ->requestJson(
                    'POST',
                    $submit,
                    [...$payload, 'review_digest' => str_repeat('b', 64)],
                    $credential,
                    $headers,
                )
                ->assertNotFound()
                ->assertJsonPath('error.code', 'E-SCOPE');
        }
        $this->requestJson('GET', $path, token: $receipt->getValue())->assertNotFound();
        $this->requestJson('GET', '/s/receipt', token: $token)->assertNotFound();
        $this->requestJson('GET', '/s/receipt', token: $receipt->getValue())->assertOk()->assertViewIs('member.app');
        $this
            ->requestJson('GET', '/s/receipts/' . $id, token: $receipt->getValue())
            ->assertStatus(303)
            ->assertRedirect('/s/receipt');
        $this->requestJson(
            'GET',
            '/s/receipts/00000000000000000000000000',
            token: $receipt->getValue(),
        )->assertNotFound();
        $this->assertDatabaseCount('evidence', 1);

        [$duplicate, $duplicateToken] = $this->start();
        $duplicatePayload = $this->prepare($duplicate, $duplicateToken, 'Different fictional payer');
        $this->requestJson('POST', $duplicate . '/submit', $duplicatePayload, $duplicateToken, [
            'HTTP_IDEMPOTENCY_KEY' => 'test-member-duplicate-01',
        ])->assertOk();
        $this->assertDatabaseCount('evidence', 2);
        $this->assertDatabaseHas('checks', ['check_number' => '00042', 'payer_name' => 'Different fictional payer']);
    }

    public function test_inert_one_time_link_promotes_correction_and_starts_distinct_replacement(): void
    {
        [$path, $token] = $this->start();
        $payload = $this->prepare($path, $token);
        $old = $this
            ->requestJson('POST', $path . '/submit', $payload, $token, [
                'HTTP_IDEMPOTENCY_KEY' => 'test-correction-original',
            ])
            ->assertOk()
            ->getCookie(MemberHttp::COOKIE, false)
            ?->getValue();
        $collector = User::factory()->create(['role' => StaffRole::Collector]);
        $id = basename($path);
        $link = $this->link($id, $collector, GrantKind::Correction);
        $check = Check::query()->where('public_id', $id)->sole();
        $custom = 'Fictional winter offering';
        new CheckCorrections()->editPurpose($collector, $id, $check->revision, [
            'kind' => 'custom',
            'label' => $custom,
        ]);
        $this
            ->get($link)
            ->assertOk()
            ->assertViewHas('page', ['screen' => 'continue'])
            ->assertDontSee(basename($link))
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertCookieMissing(MemberHttp::COOKIE);
        $this->assertDatabaseHas('member_grants', ['credential' => 'link', 'redeemed_at' => null]);
        $this->requestJson('GET', '/s/fix', token: $old)->assertNotFound();
        $cookie = $this->redeem($link);
        $this->requestJson('POST', '/s/c/redeem', ['token' => basename($link)])->assertNotFound();
        $this->requestJson('GET', '/s/receipt', token: $old)->assertNotFound();
        $this
            ->requestJson('GET', '/s/fix', token: $cookie)
            ->assertOk()
            ->assertViewHas('page', [
                'screen' => 'fix',
                'kind' => 'correction',
                'draft_url' => $path,
                'affected_fields' => ['amount'],
            ]);
        $correctionGrant = MemberGrant::query()->where('token_hash', hash('sha256', $cookie))->sole();
        $draft = $this
            ->requestJson('GET', $path, token: $cookie)
            ->assertOk()
            ->assertHeader(self::DRAFT_EXPIRY, str_replace(' ', 'T', $correctionGrant->expires_at) . '+00:00')
            ->assertJsonPath('check_version', 2)
            ->assertJsonPath('values.purpose_category_id', null)
            ->assertJsonPath('staged_custom_purpose', $custom)
            ->assertJsonMissingPath('values.custom_purpose');
        $this->requestJson('GET', $path)->assertNotFound();
        $this->requestJson(
            'PATCH',
            $path,
            [
                'expected_revision' => $draft->json('revision'),
                'custom_purpose' => 'Member-supplied purpose',
            ],
            $cookie,
        )->assertUnprocessable();
        $this->requestJson(
            'PATCH',
            $path,
            [
                'expected_revision' => $draft->json('revision'),
                'staged_custom_purpose' => 'Member-supplied purpose',
            ],
            $cookie,
        )->assertUnprocessable();
        $edit = $this
            ->requestJson(
                'PATCH',
                $path,
                ['expected_revision' => $draft->json('revision'), 'amount' => '124.00'],
                $cookie,
            )
            ->assertOk()
            ->assertJsonPath('staged_custom_purpose', $custom);
        $review = $this
            ->requestJson('POST', $path . '/review', ['expected_revision' => $edit->json('revision')], $cookie)
            ->assertOk()
            ->assertJsonPath('payload.amount_display', '$124.00')
            ->assertJsonPath('payload.custom_purpose', $custom)
            ->assertJsonPath('payload.purpose_label_zh', $custom)
            ->assertJsonPath('payload.purpose_label_en', $custom);
        $this
            ->requestJson(
                'POST',
                $path . '/submit',
                [...$payload, 'expected_revision' => $edit->json('revision')],
                $cookie,
                ['HTTP_IDEMPOTENCY_KEY' => 'test-member-stale-purpose'],
            )
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REVIEW-STALE');
        $this->requestJson(
            'POST',
            $path . '/submit',
            [
                ...$payload,
                'expected_revision' => $edit->json('revision'),
                'review_digest' => $review->json('review_digest'),
            ],
            $cookie,
            ['HTTP_IDEMPOTENCY_KEY' => 'test-member-correction-01'],
        )->assertOk();
        $this->assertDatabaseHas('evidence', ['version' => 1, 'review_digest' => $payload['review_digest']]);
        $this->assertDatabaseHas('evidence', ['version' => 2, 'review_digest' => $review->json('review_digest')]);
        $this->assertDatabaseHas('checks', ['public_id' => $id, 'current_version' => 2, 'custom_purpose' => $custom]);

        $link = $this->link($id, $collector, GrantKind::Replacement);
        $replacement = '/s/replacements/' . $id . '/drafts';
        $this->requestJson('POST', $replacement, token: $cookie)->assertNotFound();
        $replacementToken = $this->redeem($link);
        $predecessorGrant = MemberGrant::query()->where('token_hash', hash('sha256', $replacementToken))->sole();
        $this
            ->requestJson('GET', '/s/fix', token: $replacementToken)
            ->assertOk()
            ->assertViewHas('page', [
                'screen' => 'fix',
                'kind' => 'replacement',
                'start_url' => $replacement,
            ]);
        $this->requestJson(
            'POST',
            '/s/replacements/00000000000000000000000000/drafts',
            token: $replacementToken,
        )->assertNotFound();
        $result = $this
            ->requestJson('POST', $replacement, token: $replacementToken)
            ->assertCreated()
            ->assertJsonPath('check_version', 1);
        self::assertNotSame($id, $result->json('public_id'));
        $this->assertDatabaseHas('checks', [
            'public_id' => $result->json('public_id'),
            'replaces_check_id' => Check::query()->where('public_id', $id)->sole()->id,
        ]);
        $this->requestJson('POST', $replacement, token: $replacementToken)->assertNotFound();
        $this->requestJson('GET', '/s/fix', token: $replacementToken)->assertNotFound();
        $this->requestJson('GET', '/s/fix', token: basename($link))->assertNotFound();

        $successorCookie = $result->getCookie(MemberHttp::COOKIE, false);
        $successorToken = $successorCookie->getValue();
        $expiry = gmdate(DATE_ATOM, $successorCookie->getExpiresTime());
        $result->assertHeader(self::DRAFT_EXPIRY, $expiry);
        self::assertNotSame($replacementToken, $successorToken);
        $this->assertDatabaseHas('member_grants', [
            'token_hash' => hash('sha256', $successorToken),
            'lineage_id' => $predecessorGrant->lineage_id,
            'kind' => 'draft',
        ]);
        $successorPath = '/s/drafts/' . $result->json('public_id');
        $this
            ->requestJson('GET', '/s/fix', token: $successorToken)
            ->assertOk()
            ->assertViewHas('page', [
                'screen' => 'fix',
                'kind' => 'replacement_resume',
                'draft_url' => $successorPath,
            ]);
        $this
            ->requestJson('GET', $successorPath, token: $successorToken)
            ->assertOk()
            ->assertHeader(self::DRAFT_EXPIRY, $expiry);
        $this->requestJson('GET', $path, token: $successorToken)->assertNotFound();
        $this->travel(25)->hours();
        $this->requestJson('GET', '/s/fix', token: $successorToken)->assertNotFound();
        $this->travelBack();
        new CheckTransitions()->transition($collector, (string) $result->json('public_id'), 1, [
            'action' => 'cancel',
            'reason' => 'Fictional withdrawal',
        ]);
        $this->requestJson('GET', '/s/fix', token: $successorToken)->assertNotFound();
    }

    public function test_separate_rate_budgets_and_member_expiry(): void
    {
        $path = '/s/' . $this->location->slug . '/drafts';
        for ($index = 0; $index < 10; $index++) {
            $result = $this->requestJson('POST', $path)->assertCreated();
        }
        $this
            ->requestJson('POST', $path)
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'E-RATE')
            ->assertHeader('Retry-After');
        $draft = '/s/drafts/' . $result->json('public_id');
        $token = $result->getCookie(MemberHttp::COOKIE, false)?->getValue();
        for ($index = 0; $index < 60; $index++) {
            $this->requestJson('PATCH', $draft, ['expected_revision' => 1], $token)->assertOk();
        }
        $this
            ->requestJson('PATCH', $draft, ['expected_revision' => 1], $token)
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'E-RATE');
        $this->requestJson('GET', $draft, token: $token)->assertOk();

        DB::table('cache')
            ->where('key', 'tds-cc-member:location:' . $this->location->id)
            ->update(['value' => '200']);
        $this->requestJson('POST', $path, headers: [
            'REMOTE_ADDR' => '192.0.2.25',
        ])->assertTooManyRequests()->assertJsonPath('error.code', 'E-RATE');
        $this->travel(25)->hours();
        $this->requestJson('GET', $draft, token: $token)->assertNotFound()->assertHeaderMissing(self::DRAFT_EXPIRY);
    }

    /** @return array{string, string} */
    private function start(): array
    {
        $response = $this->requestJson('POST', '/s/' . $this->location->slug . '/drafts')->assertCreated();
        $cookie = $response->getCookie(MemberHttp::COOKIE, false);
        self::assertNotNull($cookie);

        return ['/s/drafts/' . $response->json('public_id'), $cookie->getValue()];
    }

    private function completeDetails(
        string $path,
        #[SensitiveParameter]
        string $token,
        int $revision,
        ?string $payer = null,
    ): TestResponse {
        return $this->requestJson(
            'PATCH',
            $path,
            [
                'expected_revision' => $revision,
                'member_name' => 'Sample Member',
                'payer_name' => $payer,
                'check_number' => '00042',
                'check_date' => '2026-01-15',
                'amount' => '123.45',
                'purpose_category_id' => $this->purpose->public_id,
            ],
            $token,
        );
    }

    /** @return array<string, mixed> */
    private function prepare(string $path, #[SensitiveParameter] string $token, ?string $payer = null): array
    {
        $this->completeDetails($path, $token, 1, $payer)->assertOk();
        $this->upload(
            $path . '/images/front',
            $token,
            2,
            UploadedFile::fake()->image('front.jpg', 900, 900),
        )->assertCreated();
        $this->upload(
            $path . '/images/back',
            $token,
            3,
            UploadedFile::fake()->image('back.jpg', 900, 900),
        )->assertCreated();
        $review = $this
            ->requestJson('POST', $path . '/review', ['expected_revision' => 4], $token)
            ->assertOk()
            ->assertJsonPath('payload.kind', 'member_ack')
            ->assertJsonPath('payload.amount_display', '$123.45')
            ->assertJsonPath('payload.payer_name', $payer)
            ->assertJsonPath('payload.intent.key', 'cc.member.acknowledge');

        return [
            'expected_revision' => 4,
            'review_digest' => $review->json('review_digest'),
            'intent' => true,
            'signature_png' => base64_encode(UploadedFile::fake()->image('fictional-stroke.png', 10, 10)->getContent()),
        ];
    }

    private function link(string $id, User $collector, GrantKind $kind): string
    {
        $check = Check::query()->where('public_id', $id)->sole();
        $input = ['action' => 'require_' . $kind->value, 'reason' => 'Fictional test update'];
        if ($kind === GrantKind::Correction) {
            $input['fields'] = ['amount'];
        }
        $changed = new CheckTransitions()->transition($collector, $id, $check->revision, $input);

        return new MemberWorkflow()->issue($collector, $id, $changed->revision, $kind, 'Fictional test link')['url'];
    }

    private function redeem(string $link): string
    {
        return $this
            ->requestJson('POST', '/s/c/redeem', ['token' => basename($link)])
            ->assertStatus(303)
            ->assertRedirect('/s/fix')
            ->getCookie(MemberHttp::COOKIE, false)
            ->getValue();
    }

    private function requestJson(
        string $method,
        string $path,
        array|string $data = '{}',
        #[SensitiveParameter]
        ?string $token = null,
        array $headers = [],
    ): TestResponse {
        return $this->call(
            $method,
            $path,
            [],
            $token === null ? [] : [MemberHttp::COOKIE => $token],
            [],
            [
                ...self::WRITE,
                'CONTENT_TYPE' => 'application/json',
                ...$headers,
            ],
            is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    private function upload(
        string $path,
        #[SensitiveParameter]
        string $token,
        int $revision,
        UploadedFile $file,
        array $headers = [],
    ): TestResponse {
        return $this->call(
            'POST',
            $path,
            ['expected_revision' => (string) $revision],
            [MemberHttp::COOKIE => $token],
            ['image' => $file],
            [
                ...self::WRITE,
                'CONTENT_TYPE' => 'multipart/form-data; boundary=test',
                'CONTENT_LENGTH' => $file->getSize() + 512,
                ...$headers,
            ],
        );
    }
}
