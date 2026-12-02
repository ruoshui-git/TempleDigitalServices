<?php

namespace Tests\Feature;

use App\CheckCollect\Fixtures\CheckPhotoFixtures;
use App\CheckCollect\Services\Catalog;
use App\CheckCollect\Services\CheckTransitions;
use App\CheckCollect\Services\MemberWorkflow;
use App\CheckCollect\Services\QuickEntry;
use App\Enums\PhotoSide;
use App\Enums\StaffRole;
use App\Models\Check;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\FakePdfBuilder;
use Spatie\LaravelPdf\Support\DummyPdf;
use Tests\Integration\FileBackedSqliteTestCase;
use ZipArchive;

// Workflow assertions share the same file-backed fixtures.
// @mago-expect lint:too-many-methods
final class BatchWorkflowTest extends FileBackedSqliteTestCase
{
    private User $collector;
    private User $admin;
    private User $secretary;
    /** @var array<string, mixed> */
    private array $location;
    /** @var array<string, mixed> */
    private array $purpose;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->collector = User::factory()->create(['role' => StaffRole::Collector]);
        $this->admin = User::factory()->create(['role' => StaffRole::Admin]);
        $this->secretary = User::factory()->create(['role' => StaffRole::Secretary]);
        $catalog = new Catalog();
        $this->location = $catalog->location($this->admin, [
            'name' => '演示收款点',
            'active' => true,
            'required' => ['front' => false, 'back' => false],
        ]);
        $this->purpose = $catalog->purpose($this->admin, [
            'name_zh' => '演示用途',
            'name_en' => 'Demo purpose',
            'active' => true,
            'sort' => 0,
        ]);
        Pdf::swap(new class extends FakePdfBuilder {
            public function save(string $path): self
            {
                parent::save($path);
                file_put_contents($path, DummyPdf::content());

                return $this;
            }
        });
    }

    public function test_batch_codes_use_the_local_creation_date_and_daily_sequence(): void
    {
        config(['app.display_timezone' => 'America/Halifax']);
        $this->actingAs($this->collector);
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(3, 59)->utc());
        $first = $this->createBatch('Fictional first batch');
        $second = $this->createBatch('Fictional second batch');
        $this->assertDatabaseHas('batches', ['public_id' => $first, 'code' => 'B-20261201-01']);
        $this->assertDatabaseHas('batches', ['public_id' => $second, 'code' => 'B-20261201-02']);
        $this->travel(1)->minutes();
        $next = $this->createBatch('Fictional next day batch');
        $this->assertDatabaseHas('batches', ['public_id' => $next, 'code' => 'B-20261202-01']);
    }

    public function test_batch_transitions_require_open_membership_current_revisions_and_affirmative_paper_handover(): void
    {
        $this->getJson('/collector/batches')->assertUnauthorized()->assertJsonPath('error.code', 'E-AUTH');
        $this->actingAs($this->secretary)->postJson('/collector/batches', [])->assertForbidden();
        $this->actingAs($this->collector);
        $source = $this->createBatch('演示甲');
        $destination = $this->createBatch('演示乙');
        $url = '/collector/batches/' . $source;
        $target = '/collector/batches/' . $destination;
        $check = $this->quick('000009');
        $record = '/collector/checks/' . $check->public_id;
        $this->actingAs($this->secretary)->getJson($record)->assertForbidden();
        $this->add($url, $check, 1)->assertNotFound()->assertJsonPath('error.code', 'E-SCOPE');
        $this
            ->actingAs($this->collector)
            ->getJson($record)
            ->assertOk()
            ->assertJsonPath('actions', static fn(array $actions) => in_array('assign_batch', $actions, true));
        $otherLocation = new Catalog()->location($this->admin, [
            'name' => 'Fictional second collection location',
            'active' => true,
            'required' => ['front' => false, 'back' => false],
        ]);
        $wrongBatch = $this->createBatch('演示异地', $otherLocation['public_id']);
        $this->add('/collector/batches/' . $wrongBatch, $check, 1)->assertConflict()->assertJsonPath(
            'error.code',
            'E-TRANSITION',
        );

        $this
            ->patchJson($url, [
                'expected_revision' => 1,
                'title' => 'Échantillon 演示甲',
                'report_heading' => '演示打印标题',
                'notes' => "演示\n备注",
            ])
            ->assertOk()
            ->assertJsonPath('revision', 2);
        $this->get('/collector/batches?filter[q]=' . rawurlencode('échantillon'))->assertInertia(
            static fn(Assert $page) => $page
                ->component('Batches/Index')
                ->where('total', 1)
                ->where('items.0.public_id', $source),
        );
        $this->getJson('/collector/batches?filter[wrong]=true')->assertUnprocessable();
        $this
            ->postJson($url . '/prepare', ['expected_revision' => 2], self::key())
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $this->postJson($url . '/reopen', ['expected_revision' => 2, 'reason' => '演示'])->assertConflict();
        $this
            ->call(
                'POST',
                $url . '/checks',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                ],
                '{"expected_revision":2,"expected_revision":2}',
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->add($url, $check, 1)->assertConflict()->assertJsonPath('error.snapshot.batch.revision', 2);
        $this->add($url, $check, 2)->assertOk()->assertJsonPath('totals.amount_cents', 2345);
        $this
            ->getJson($record)
            ->assertOk()
            ->assertJsonPath('batch_public_id', $source)
            ->assertJsonPath('actions', static fn(array $actions) => !in_array('assign_batch', $actions, true));
        $check->refresh();
        $this->add($target, $check, 1)->assertConflict()->assertJsonPath('error.code', 'E-TRANSITION');
        $move = $url . '/checks/' . $check->public_id . '/move';
        $moving = [
            'expected_revision' => 3,
            'expected_check_revision' => $check->revision,
            'destination_public_id' => $destination,
            'expected_destination_revision' => 1,
        ];
        $this
            ->postJson($move, [...$moving, 'expected_destination_revision' => 2])
            ->assertConflict()
            ->assertJsonPath('error.snapshot.destination.revision', 1);
        $this
            ->postJson($move, $moving)
            ->assertOk()
            ->assertJsonPath('source.revision', 4)
            ->assertJsonPath('source.totals.count', 0)
            ->assertJsonPath('destination.revision', 2)
            ->assertJsonPath('destination.totals.count', 1);
        $check->refresh();
        $remove = $target . '/checks/' . $check->public_id;
        $this->deleteJson($remove, [
            'expected_revision' => 1,
            'expected_check_revision' => $check->revision,
        ])->assertConflict();
        $this
            ->deleteJson($remove, ['expected_revision' => 2, 'expected_check_revision' => $check->revision])
            ->assertOk()
            ->assertJsonPath('revision', 3)
            ->assertJsonPath('totals.count', 0);
        $this->add($url, $check->refresh(), 4)->assertOk();

        $this
            ->postJson($url . '/prepare', ['expected_revision' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('Idempotency-Key');
        $key = self::key();
        $payload = ['expected_revision' => 5];
        $first = $this
            ->postJson($url . '/prepare', $payload, $key)
            ->assertOk()
            ->assertJsonPath('batch.revision', 6)
            ->assertJsonPath('prepared_report.report_revision', 1)
            ->json('prepared_report');
        $this
            ->postJson($url . '/prepare', ['expected_revision' => 6], $key)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-IDEMP-MISMATCH');
        $this
            ->deleteJson($url . '/checks/' . $check->public_id, [
                'expected_revision' => 6,
                'expected_check_revision' => $check->refresh()->revision,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-BATCH-FROZEN');
        $this
            ->patchJson($url, [
                'expected_revision' => 6,
                'title' => '演示修改',
                'report_heading' => '演示打印',
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-BATCH-FROZEN');

        $this->postJson($url . '/reopen', ['expected_revision' => 6, 'reason' => '请重新打印'])->assertOk();
        $this
            ->postJson($url . '/prepare', ['expected_revision' => 7], self::key())
            ->assertOk()
            ->assertJsonPath('prepared_report.report_revision', 2);
        $this
            ->postJson($url . '/prepare', $payload, $key)
            ->assertOk()
            ->assertJsonPath('batch.revision', 8)
            ->assertJsonPath('prepared_report.report_revision', 1)
            ->assertJsonPath('prepared_report.pdf_sha256', $first['pdf_sha256'])
            ->assertJsonPath('prepared_report.invalidated_at', static fn($value) => is_string($value));

        $paper = ['expected_revision' => 8, 'selected_revision' => 2, 'confirmation' => true];
        $this
            ->postJson($url . '/submit', [...$paper, 'confirmation' => false], self::key())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation');
        $this
            ->postJson($url . '/submit', [...$paper, 'selected_revision' => 1], self::key())
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REPORT-REVISION')
            ->assertJsonPath('error.snapshot.batch.revision', 8);
        $this->assertHandoverNeedsPdf($url . '/submit', $paper, 0);
        $this->assertDatabaseHas('batches', ['public_id' => $source, 'status' => 'prepared', 'revision' => 8]);
        $submissionKey = self::key();
        $this
            ->postJson($url . '/submit', $paper, $submissionKey)
            ->assertOk()
            ->assertJsonPath('report.handover.confirmation.zh', '我已将支票原件及签名报表移交总秘书处')
            ->assertJsonPath('effective_revision', 2);
        $this
            ->postJson($url . '/submit', $paper, $submissionKey)
            ->assertOk()
            ->assertJsonPath('report.report_revision', 2);
        $this->postJson($url . '/reopen', ['expected_revision' => 9, 'reason' => '禁止重新打开'])->assertConflict();
        $this
            ->get('/batches/' . $source . '/reports/1/print')
            ->assertOk()
            ->assertSee('已失效');

        $this->actingAs($this->secretary);
        $this->get('/secretary/batches/' . $destination)->assertNotFound();
        $this->get('/secretary/batches/' . $source . '?revision=1')->assertNotFound();
        $this->get('/batches/' . $source . '/reports/1/pdf')->assertNotFound();
        $this->get('/secretary/batches/' . $source)->assertInertia(
            static fn(Assert $page) => $page
                ->component('Secretary/Show')
                ->where('effective_revision', 2)
                ->has('revisions', 1)
                ->where('manifest.totals.count', 1),
        );
    }

    public function test_secretary_exports_are_bound_to_the_selected_manifest_and_archive_is_cleaned_and_audited(): void
    {
        $this->actingAs($this->collector);
        $batch = $this->createBatch('演示批次与导出');
        $base = '/collector/batches/' . $batch;
        $signed = $this->signed();
        $formula = $this->quick('000008');
        $this->add($base, $signed, 1)->assertOk();
        $this->add($base, $formula, 2)->assertOk();
        $view = $this->postJson($base . '/prepare', ['expected_revision' => 3], self::key())->assertOk();
        $checksum = $view->json('prepared_report.manifest_sha256');
        $root = '/batches/' . $batch . '/reports/1';

        $this->actingAs($this->secretary);
        $this->get('/secretary/batches/' . $batch)->assertNotFound();
        $this->get($root . '/print')->assertNotFound();
        $this->get($root . '/pdf', ['Range' => 'bytes=99999999-'])->assertNotFound();
        $this->get($root . '/xlsx')->assertNotFound();
        $this->postJson($root . '/archive', [], [], JSON_FORCE_OBJECT)->assertNotFound();

        $this->actingAs($this->collector);
        $result = $this->submitBatch($base, 4);
        $manifest = $result->json('manifest');
        $signedRow = $manifest['rows'][0];
        $this->assertSame($signed->public_id, $signedRow['check_public_id']);
        $slots = '/rows/' . $signed->public_id . '/files/';
        $photo = $root . $slots . 'front/' . $signedRow['images']['front'];
        $sign = $root . $slots . 'signature/' . $signedRow['evidence']['signature_sha256'];
        $ack = $root . $slots . 'acknowledgment/' . $signedRow['acknowledgment_sha256'];
        $this->actingAs($this->secretary);

        $detail = '/secretary/batches/' . $batch;
        $this
            ->get($detail, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertInertia(fn(Assert $page) => $page->where('handoverName', $this->collector->name));

        config(['laravel-pdf.demo' => true]);
        $this
            ->get($root . '/print')
            ->assertOk()
            ->assertSee('批次编号 ' . $manifest['batch']['code'])
            ->assertSee('演示数据')
            ->assertSee('演示数据 · SAMPLE')
            ->assertSee('合计：2 张支票 · $33.45')
            ->assertSee($checksum);
        $pdf = $this->get($root . '/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf->assertDownload('batch-' . $batch . '-r1.pdf')->assertStreamedContent(DummyPdf::content());
        $this
            ->get($root . '/pdf', ['Range' => 'bytes=0-3'])
            ->assertStatus(206)
            ->assertStreamedContent('%PDF');
        $this->get($root . '/pdf', ['Range' => 'bytes=99999999-'])->assertStatus(416)->assertJsonPath(
            'error.code',
            'E-RANGE',
        );
        $this->get($root . '/pdf', ['If-None-Match' => $pdf->headers->get('ETag')])->assertStatus(304);

        $this->get($photo, ['Range' => 'bytes=0-1'])->assertStatus(206)->assertStreamedContent("\xff\xd8");
        $this
            ->get($sign)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertDownload($signed->public_id . '-signature.png');
        $acknowledgment = $this
            ->get($ack)
            ->assertOk()
            ->assertDownload($signed->public_id . '-acknowledgment.json')
            ->streamedContent();
        $this->assertSame($signedRow['acknowledgment_sha256'], hash('sha256', $acknowledgment));
        $this->get($root . $slots . 'back/' . $signedRow['images']['front'], [
            'Range' => 'bytes=0-1',
        ])->assertNotFound();
        $this->get($root . $slots . 'front/' . str_repeat('0', 64))->assertNotFound();
        $this->get(
            $root . '/rows/' . $formula->public_id . '/files/front/' . $signedRow['images']['front'],
        )->assertNotFound();
        $this->get(str_replace('/reports/1/', '/reports/2/', $photo))->assertNotFound();

        $workbook = $this
            ->get($root . '/xlsx')
            ->assertOk()
            ->assertDownload('batch-' . $batch . '-r1.xlsx')
            ->streamedContent();
        $this->assertWorkbook($workbook, $batch, $checksum);
        $this->postJson($root . '/archive', ['wrong' => true])->assertUnprocessable();

        $archive = $this
            ->postJson($root . '/archive', [], [], JSON_FORCE_OBJECT)
            ->assertOk()
            ->assertDownload('batch-' . $batch . '-r1.zip')
            ->streamedContent();
        $this->assertArchive($archive, $manifest, $checksum, $acknowledgment);
        $this->assertSame([], Storage::disk('local')->files('batch-export-tmp'));
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => strtoupper($this->secretary->public_id),
            'action' => 'batch.archive',
            'subject_public_id' => $batch,
            'changes' => '{"report_revision":1}',
        ]);

        $this->post('/locale', ['locale' => 'en'])->assertRedirect($detail);

        $pdfPath = DB::table('batch_reports')->value('pdf_path');
        Storage::disk('local')->delete($pdfPath);
        $this->postJson($root . '/archive', [], [], JSON_FORCE_OBJECT)->assertNotFound();
        $this->assertSame([], Storage::disk('local')->files('batch-export-tmp'));
        $this->assertSame(1, DB::table('audit_events')->where('action', 'batch.archive')->count());
    }

    public function test_pending_amendments_are_visible_but_do_not_replace_the_effective_revision_until_handover(): void
    {
        $this->actingAs($this->collector);
        $batch = $this->createBatch('演示更正');
        $base = '/collector/batches/' . $batch;
        $check = $this->quick('000093');
        $this->add($base, $check, 1)->assertOk();
        $this->postJson($base . '/prepare', ['expected_revision' => 2], self::key())->assertOk();
        $original = $this->submitBatch($base, 3)->json('manifest');
        $amend = '/admin/batches/' . $batch . '/amendments';
        $amendment = [
            'expected_base_revision' => 1,
            'reason' => '演示金额录入更正',
            'deltas' => [
                ['check_public_id' => $check->public_id, 'field' => 'amount_cents', 'before' => 2345, 'after' => 2500],
                ['check_public_id' => $check->public_id, 'field' => 'notes', 'before' => '-1+1', 'after' => '更正备注'],
            ],
        ];
        $this->postJson($amend, $amendment, self::key())->assertForbidden();
        $this->actingAs($this->secretary)->postJson($amend, $amendment, self::key())->assertForbidden();
        $this->actingAs($this->admin);
        $wrong = $amendment;
        $wrong['deltas'][0]['before'] = 2344;
        $this
            ->postJson($amend, $wrong, self::key())
            ->assertConflict()
            ->assertJsonPath('error.snapshot.latest_published_revision', 1);
        $published = $this
            ->postJson($amend, $amendment, self::key())
            ->assertCreated()
            ->assertJsonPath('manifest.rows.0.divergence.amount', true)
            ->assertJsonPath('manifest.totals.amount_cents', 2500)
            ->assertJsonPath('report.handover', null)
            ->assertJsonPath('effective_revision', 1);
        $this->assertSame($original['rows'][0]['evidence'], $published->json('manifest.rows.0.evidence'));
        $this->assertDatabaseCount('batch_amendments', 2);
        $this->assertSame(2345, $check->refresh()->amount_cents);
        $this
            ->postJson($amend, $amendment, self::key())
            ->assertConflict()
            ->assertJsonPath('error.snapshot.latest_published_revision', 2);

        $second = [
            'expected_base_revision' => 2,
            'reason' => '演示备注再次更正',
            'deltas' => [
                [
                    'check_public_id' => $check->public_id,
                    'field' => 'notes',
                    'before' => '更正备注',
                    'after' => '最终更正',
                ],
            ],
        ];
        $this->postJson($amend, $second, self::key())->assertCreated()->assertJsonCount(3, 'manifest.amendments');
        $paper = ['selected_revision' => 3, 'confirmation' => true];
        $handover = $base . '/reports/3/handover';
        $this->postJson($handover, $paper, self::key())->assertForbidden();

        $this->actingAs($this->secretary);
        $detail = '/secretary/batches/' . $batch;
        $this->get($detail)->assertInertia(static fn(Assert $page) => $page->where('report.report_revision', 1));
        $this->get('/secretary/batches?filter[date_from]=2026-02-01&filter[date_to]=2026-02-01')->assertInertia(
            static fn(Assert $page) => $page->where('total', 1)->where('items.0.totals.amount_cents', 2345),
        );
        $this->get($detail . '?revision=2')->assertInertia(
            static fn(Assert $page) => $page
                ->where('report.report_revision', 2)
                ->where('report.handover', null)
                ->where('effective_revision', 1),
        );
        $this
            ->get('/batches/' . $batch . '/reports/2/print')
            ->assertOk()
            ->assertSee('待移交的更正版');
        $this
            ->get('/batches/' . $batch . '/reports/2/xlsx')
            ->assertOk()
            ->assertDownload()
            ->streamedContent();
        $this->postJson($handover, $paper, self::key())->assertForbidden();

        $this->actingAs($this->collector);
        $this->postJson($handover, [...$paper, 'selected_revision' => 2], self::key())->assertConflict();
        $this->assertHandoverNeedsPdf($handover, $paper, 1);
        $this->postJson($handover, $paper, self::key())->assertCreated()->assertJsonPath('effective_revision', 3);
        $this
            ->postJson($base . '/reports/2/handover', [...$paper, 'selected_revision' => 2], self::key())
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-REPORT-REVISION');
        $this
            ->actingAs($this->secretary)
            ->get($detail)
            ->assertInertia(
                static fn(Assert $page) => $page->where('report.report_revision', 3)->where(
                    'manifest.totals.amount_cents',
                    2500,
                ),
            );
    }

    public function test_category_rename_preserves_evidence_and_warns_only_when_the_purpose_changes(): void
    {
        $this->actingAs($this->collector);
        $batch = $this->createBatch('Fictional purpose correction');
        $base = '/collector/batches/' . $batch;
        $check = $this->signed();
        $this->add($base, $check, 1)->assertOk();
        new Catalog()->purpose(
            $this->admin,
            [
                'name_zh' => '演示新用途',
                'name_en' => 'Renamed demo purpose',
                'active' => true,
                'sort' => 0,
            ],
            $this->purpose['public_id'],
        );

        $this->postJson($base . '/prepare', ['expected_revision' => 2], self::key())->assertOk();
        $original = $this
            ->submitBatch($base, 3)
            ->assertJsonPath('manifest.rows.0.purpose_label_zh', '演示新用途')
            ->assertJsonPath('manifest.rows.0.purpose_label_en', 'Renamed demo purpose')
            ->assertJsonPath('manifest.rows.0.evidence.payload.purpose_label_zh', $this->purpose['name_zh'])
            ->assertJsonPath('manifest.rows.0.evidence.payload.purpose_label_en', $this->purpose['name_en'])
            ->assertJsonPath('manifest.rows.0.divergence.purpose', false);

        $this->actingAs($this->admin);
        $amended = $this
            ->postJson(
                '/admin/batches/' . $batch . '/amendments',
                [
                    'expected_base_revision' => 1,
                    'reason' => 'Fictional purpose recording correction',
                    'deltas' => [
                        [
                            'check_public_id' => $check->public_id,
                            'field' => 'purpose',
                            'before' => [
                                'purpose_category_id' => $this->purpose['public_id'],
                                'purpose_label_zh' => '演示新用途',
                                'purpose_label_en' => 'Renamed demo purpose',
                                'custom_purpose' => null,
                            ],
                            'after' => ['kind' => 'custom', 'label' => 'Fictional custom purpose'],
                        ],
                    ],
                ],
                self::key(),
            )
            ->assertCreated()
            ->assertJsonPath('manifest.rows.0.divergence.purpose', true);
        $this->assertSame($original->json('manifest.rows.0.evidence'), $amended->json('manifest.rows.0.evidence'));
    }

    public function test_report_render_failure_has_the_sanitized_contract_envelope(): void
    {
        $this->actingAs($this->collector);
        $batch = $this->createBatch('演示渲染失败');
        $base = '/collector/batches/' . $batch;
        $check = $this->quick('000001');
        $revision = $this
            ->postJson($base . '/checks', [
                'check_public_id' => $check->public_id,
                'expected_check_revision' => $check->revision,
                'expected_revision' => 1,
            ])
            ->assertOk()
            ->json('revision');
        config(['laravel-pdf.fonts.regular' => storage_path('missing-test-font.otf')]);

        $this
            ->postJson($base . '/prepare', ['expected_revision' => $revision], self::key())
            ->assertInternalServerError()
            ->assertExactJson([
                'error' => ['code' => 'E-UNEXPECTED', 'message' => __('check_collect.errors.E-UNEXPECTED')],
            ]);
        $this->assertDatabaseHas('batches', ['public_id' => $batch, 'status' => 'open', 'revision' => $revision]);
        $this->assertDatabaseCount('batch_reports', 0);
        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    /** @param array{selected_revision: int, confirmation: bool, expected_revision?: int} $paper */
    private function assertHandoverNeedsPdf(string $url, array $paper, int $handovers): void
    {
        $path = DB::table('batch_reports')->where('report_revision', $paper['selected_revision'])->value('pdf_path');
        $disk = Storage::disk('local');
        $pdf = $disk->get($path);
        $this->assertNotNull($pdf);

        $disk->delete($path);
        $this->postJson($url, $paper, self::key())->assertConflict()->assertJsonPath('error.code', 'E-REPORT-REVISION');
        $this->assertDatabaseCount('batch_handovers', $handovers);

        $disk->put($path, $pdf . "\n% Fictional corruption");
        $this->postJson($url, $paper, self::key())->assertConflict()->assertJsonPath('error.code', 'E-REPORT-REVISION');
        $this->assertDatabaseCount('batch_handovers', $handovers);
        $disk->put($path, $pdf);
    }

    private function createBatch(string $title, ?string $location = null): string
    {
        return $this
            ->postJson('/collector/batches', [
                'title' => $title,
                'report_heading' => '演示专用报表',
                'notes' => '演示批次备注',
                'location_public_id' => $location ?? $this->location['public_id'],
            ])
            ->assertCreated()
            ->assertJsonPath('revision', 1)
            ->json('public_id');
    }

    private function quick(string $number): Check
    {
        return new QuickEntry()->quickEntry($this->collector, [
            'location_public_id' => $this->location['public_id'],
            'values' => [
                'member_name' => '=1+1',
                'payer_name' => '@SUM(1,2)',
                'contact' => null,
                'check_number' => $number,
                'check_date' => '2026-02-01',
                'amount' => '23.45',
                'purpose' => ['kind' => 'custom', 'label' => '+1+1'],
                'notes' => '-1+1',
                'staff_notes' => null,
            ],
            'custody' => 'received',
            'verification' => ['verification' => 'verified', 'note' => null],
            'accept' => true,
            'replaces_check_id' => null,
            'override' => null,
            'attestation' => ['intent' => true],
        ]);
    }

    private function signed(): Check
    {
        $member = new MemberWorkflow();
        $draft = $member->start($this->location['slug'], Locale::Chinese);
        $id = $draft['draft']['public_id'];
        $token = $draft['credential']->token();
        $member->edit($token, $id, Locale::Chinese, 1, [
            'member_name' => '虚构信众甲',
            'check_number' => '000003',
            'check_date' => '2026-01-28',
            'amount' => '10.00',
            'purpose_category_id' => $this->purpose['public_id'],
        ]);
        $imageBytes = CheckPhotoFixtures::front((string) config('laravel-pdf.fonts.regular'));
        $member->photo($token, $id, Locale::Chinese, 2, PhotoSide::Front, $imageBytes);

        $ink = imagecreatetruecolor(24, 24);
        imagefill($ink, 0, 0, 0xFFFFFF);
        imageline($ink, 1, 2, 22, 9, 0);
        ob_start();
        imagepng($ink);
        $review = $member->review($token, $id, Locale::Chinese, 3);
        $member->submit($token, $id, Locale::Chinese, (string) Str::ulid(), [
            'expected_revision' => 3,
            'review_digest' => $review['review_digest'],
            'signature_png' => base64_encode((string) ob_get_clean()),
            'intent' => true,
        ]);
        $check = Check::query()->where('public_id', $id)->firstOrFail();
        $transitions = new CheckTransitions();
        $check = $transitions->receive($this->collector, $id, $check->revision);
        $check = $transitions->verify($this->collector, $id, $check->revision, [
            'verification' => 'verified',
            'note' => null,
        ]);

        return $transitions->transition($this->collector, $id, $check->revision, ['action' => 'accept']);
    }

    private function add(string $base, Check $check, int $revision): TestResponse
    {
        return $this->postJson($base . '/checks', [
            'expected_revision' => $revision,
            'expected_check_revision' => $check->revision,
            'check_public_id' => $check->public_id,
        ]);
    }

    private function submitBatch(string $base, int $expected): TestResponse
    {
        return $this->postJson(
            $base . '/submit',
            [
                'expected_revision' => $expected,
                'selected_revision' => 1,
                'confirmation' => true,
            ],
            self::key(),
        )->assertOk();
    }

    /** @return array<string, string> */
    private static function key(): array
    {
        return ['Idempotency-Key' => (string) Str::ulid()];
    }

    private function assertWorkbook(string $bytes, string $batch, string $checksum): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tds-xlsx-');
        file_put_contents($path, $bytes);
        try {
            $workbook = IOFactory::load($path);
            $records = $workbook->getSheet(0);
            $this->assertSame(['支票记录', '元数据'], $workbook->getSheetNames());
            $this->assertSame('A2', $records->getFreezePane());
            $this->assertNull($records->getCell('C2')->getValue());
            foreach ([
                'B3' => '=1+1',
                'C3' => '@SUM(1,2)',
                'D3' => '000008',
                'F3' => '+1+1',
                'H3' => '-1+1',
            ] as $key => $text) {
                $this->assertSame(DataType::TYPE_STRING, $records->getCell($key)->getDataType());
                $this->assertSame($text, $records->getCell($key)->getValue());
            }
            $this->assertSame(DataType::TYPE_NUMERIC, $records->getCell('E3')->getDataType());
            $this->assertSame('2026-02-01', $records->getCell('E3')->getFormattedValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $records->getCell('G3')->getDataType());
            $this->assertSame(2, $records->getCell('A4')->getValue());
            $this->assertSame('表格合计 · Spreadsheet total', $records->getCell('F4')->getValue());
            $this->assertSame('=SUM(G2:G3)', $records->getCell('G4')->getValue());
            $this->assertEqualsWithDelta(33.45, $records->getCell('G4')->getCalculatedValue(), 0.00001);
            $this->assertSame(33.45, $records->getCell('H4')->getValue());
            $this->assertSame('系统合计 · Recorded total', $records->getCell('I4')->getValue());
            $metadata = $workbook->getSheet(1);
            $this->assertSame($batch, $metadata->getCell('B1')->getValue());
            $this->assertSame(1, $metadata->getCell('B2')->getValue());
            $this->assertSame($checksum, $metadata->getCell('B4')->getValue());
            $this->assertSame('批次编号 · Batch code', $metadata->getCell('A6')->getValue());
            $this->assertSame(
                DB::table('batches')->where('public_id', $batch)->value('code'),
                $metadata->getCell('B6')->getValue(),
            );
        } finally {
            unlink($path);
        }
    }

    /** @param array<string, mixed> $manifest */
    private function assertArchive(string $bytes, array $manifest, string $checksum, string $ack): void
    {
        $path = tempnam(sys_get_temp_dir(), 'tds-zip-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        try {
            $raw = $zip->getFromName('manifest.json');
            $this->assertSame($checksum, hash('sha256', $raw));
            $stored = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($manifest, $stored);
            $this->assertSame(
                array_sum(array_column($stored['rows'], 'amount_cents')),
                $stored['totals']['amount_cents'],
            );
            $this->assertCount($stored['totals']['count'], $stored['rows']);
            $signed = $stored['rows'][0]['check_public_id'];
            $staff = $stored['rows'][1]['check_public_id'];
            $files = [
                'acknowledgments/' . $signed . '.json',
                'acknowledgments/' . $staff . '.json',
                'images/' . $signed . '/front.jpg',
                'manifest.json',
                'records.xlsx',
                'report.pdf',
                'signatures/' . $signed . '.png',
            ];
            sort($files, SORT_STRING);
            $this->assertSame(count($files) + 1, $zip->numFiles);
            $lines = '';
            foreach ($files as $file) {
                $content = $zip->getFromName($file);
                $this->assertIsString($content);
                $lines .= hash('sha256', $content) . '  ' . $file . "\n";
            }
            $this->assertSame($lines, $zip->getFromName('files.sha256'));
            $this->assertSame($ack, $zip->getFromName('acknowledgments/' . $signed . '.json'));
            $this->assertWorkbook($zip->getFromName('records.xlsx'), $manifest['batch']['public_id'], $checksum);
        } finally {
            $zip->close();
            unlink($path);
        }
    }
}
