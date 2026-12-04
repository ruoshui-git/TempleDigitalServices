<?php

namespace Tests\Integration;

use App\Enums\StaffRole;
use App\Models\User;
use App\Models\Workstation;
use App\ServiceDesk\Devices;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use stdClass;

// Integration scenarios share the same file-backed workstation and device fixtures.
// @mago-expect lint:too-many-methods
final class ServiceDeskCoreTest extends FileBackedSqliteTestCase
{
    private const string ORIGIN = 'https://localhost';
    private const string STATION = '01K00DE0000000000000000001';
    private const string OTHER = '01K00DE0000000000000000002';
    private const string ASSET = '01K00DE0000000000000000003';
    private const array NO_BATTERY = [
        'battery_level' => null,
        'battery_charging' => null,
        'battery_reported_at' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->travelTo(Date::parse('2026-12-02 14:20:12', 'UTC'));
        $this->station(self::STATION);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_pairing_issuance_expiry_consumption_rotation_and_revoke(): void
    {
        $endpoint = self::ORIGIN . '/console/workstations/' . self::STATION;
        $admin = User::factory()->create(['role' => StaffRole::Admin]);
        $employee = User::factory()->create();
        $this->getJson($endpoint . '/state')->assertNotFound();
        $this
            ->actingAs($employee)
            ->post($endpoint . '/pairings')
            ->assertForbidden();
        $this->postJson(self::ORIGIN . '/console/workstations', ['name' => 'Sample'])->assertForbidden();
        $this
            ->actingAs($admin)
            ->postJson(self::ORIGIN . '/console/workstations', ['name' => ' Sample counter '])
            ->assertCreated()
            ->assertExactJson([
                'public_id' => DB::table('workstations')->latest('id')->value('public_id'),
                'name' => 'Sample counter',
                'generation' => 0,
                'last_seen_at' => null,
                'presence' => 'offline',
                'paired' => false,
                'battery' => null,
                'active_session' => null,
            ]);

        $old = $this
            ->post($endpoint . '/pairings')
            ->assertCreated()
            ->json('code');
        $code = $this
            ->post($endpoint . '/pairings')
            ->assertCreated()
            ->assertJsonPath('expires_at', '2026-12-02 14:30:12')
            ->json('code');
        self::assertMatchesRegularExpression('/\A[' . Devices::ALPHABET . ']{8}\z/', $code);
        self::assertDatabaseHas('workstation_pairings', [
            'code_hash' => hash('sha256', $old),
            'consumed_at' => '2026-12-02 14:20:12',
        ]);
        Auth::forgetGuards();
        $this
            ->postJson(self::ORIGIN . '/kiosk/pair', ['code' => $old])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-PAIR-CODE');
        $first = $this
            ->postJson(self::ORIGIN . '/kiosk/pair', ['code' => strtolower($code)])
            ->assertOk()
            ->assertExactJson($this->idle(0));
        $cookie = $first->getCookie(Devices::COOKIE, false);
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertNull($cookie->getDomain());
        self::assertSame('/', $cookie->getPath());
        self::assertSame('strict', $cookie->getSameSite());
        self::assertSame(365 * 86_400, $cookie->getExpiresTime() - Date::now()->timestamp);
        $token = $first->getCookie(Devices::COOKIE)?->getValue();
        self::assertIsString($token);
        self::assertDatabaseHas('workstations', ['device_token_hash' => hash('sha256', $token)]);
        $this->postJson(self::ORIGIN . '/kiosk/pair', ['code' => $code])->assertUnprocessable();

        $this
            ->withCookie(Devices::COOKIE, $token)
            ->getJson(self::ORIGIN . '/kiosk/state')
            ->assertOk();
        $this->travel(5)->seconds();
        $this->getJson(self::ORIGIN . '/kiosk/state', ['TDS-Kiosk-Battery' => '34;charging'])->assertOk();
        self::assertDatabaseHas('workstations', ['public_id' => self::STATION, 'battery_level' => 34]);
        $code = $this
            ->actingAs($admin)
            ->post($endpoint . '/pairings')
            ->assertCreated()
            ->json('code');
        $second = $this
            ->postJson(self::ORIGIN . '/kiosk/pair', ['code' => $code])
            ->assertOk()
            ->getCookie(Devices::COOKIE)
            ?->getValue();
        self::assertIsString($second);
        self::assertNotSame($token, $second);
        self::assertDatabaseHas('workstations', ['public_id' => self::STATION, ...self::NO_BATTERY]);
        $this
            ->getJson(self::ORIGIN . '/kiosk/state', [
                'If-None-Match' => 'W/"' . self::STATION . '.0.0"',
                'TDS-Kiosk-Battery' => '35;discharging',
            ])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'E-AUTH');
        $this
            ->withCookie(Devices::COOKIE, $second)
            ->getJson(self::ORIGIN . '/kiosk/state')
            ->assertOk();
        $this->travel(5)->seconds();
        $this->getJson(self::ORIGIN . '/kiosk/state', ['TDS-Kiosk-Battery' => '35;discharging'])->assertOk();
        $this
            ->actingAs($employee)
            ->delete($endpoint . '/pairing')
            ->assertForbidden();
        self::assertDatabaseHas('workstations', ['public_id' => self::STATION, 'battery_level' => 35]);

        $unused = $this
            ->actingAs($admin)
            ->post($endpoint . '/pairings')
            ->assertCreated()
            ->json('code');
        $this->delete($endpoint . '/pairing')->assertNoContent();
        $this->getJson(self::ORIGIN . '/kiosk/state', ['TDS-Kiosk-Battery' => '36;charging'])->assertUnauthorized();
        self::assertDatabaseHas('workstations', ['public_id' => self::STATION, ...self::NO_BATTERY]);
        $this->postJson(self::ORIGIN . '/kiosk/pair', ['code' => $unused])->assertUnprocessable();
        $this
            ->postJson(self::ORIGIN . '/kiosk/pair', ['code' => '22222222'])
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'E-RATE')
            ->assertHeader('Retry-After', '50');

        $aged = $this
            ->post($endpoint . '/pairings')
            ->assertCreated()
            ->json('code');
        $this->travel(10)->minutes();
        $this->postJson(self::ORIGIN . '/kiosk/pair', ['code' => $aged])->assertUnprocessable();
    }

    public function test_pairing_and_rotation_audit_events_commit_with_the_device_credentials(): void
    {
        $station = Workstation::query()->where('public_id', self::STATION)->firstOrFail();
        [$paired, $initialToken] = Devices::pair(Devices::issue($station)['code']);
        $rotation = Devices::issue($paired)['code'];
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER prevent_rotation_audit BEFORE INSERT ON audit_events
            WHEN NEW.action = 'workstation.credential_rotated'
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END;
            SQL);

        try {
            Devices::pair($rotation);
            self::fail('Rotation unexpectedly succeeded without its audit event.');
        } catch (QueryException $error) {
            self::assertStringContainsString('fixture audit failure', $error->getMessage());
        }
        self::assertDatabaseHas('workstation_pairings', [
            'code_hash' => hash('sha256', $rotation),
            'consumed_at' => null,
        ]);
        self::assertSame($paired->id, Devices::resolve($initialToken)->id);
        self::assertDatabaseCount('audit_events', 1);

        DB::statement('DROP TRIGGER prevent_rotation_audit');
        [, $replacement] = Devices::pair($rotation);
        self::assertSame($paired->id, Devices::resolve($replacement)->id);
        self::assertDatabaseCount('audit_events', 3);
        $events = DB::table('audit_events')->orderBy('id')->get();
        self::assertSame(
            ['workstation.paired', 'workstation.paired', 'workstation.credential_rotated'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            self::assertSame('kiosk', $event->actor_type);
            self::assertSame(self::STATION, $event->actor_id);
            self::assertSame(self::STATION, $event->subject_public_id);
            self::assertSame('{"generation":0}', $event->changes);
            self::assertNull($event->reason);
        }
    }

    public function test_staff_scope_revision_conflicts_and_intervention_for_session_transitions(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create(['role' => StaffRole::Admin]);
        $endpoint = self::ORIGIN . '/console/workstations/' . self::STATION;
        $this->getJson(self::ORIGIN . '/console/workstations')->assertUnauthorized();
        $this
            ->actingAs(User::factory()->unverified()->create())
            ->getJson(self::ORIGIN . '/console/workstations')
            ->assertUnauthorized();
        $this->actingAs($employee)->getJson('http://localhost/console/workstations')->assertNotFound();
        $this
            ->postJson($endpoint . '/sessions', ['expected_generation' => 1])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION');
        $this->postJson($endpoint . '/reset', [
            'expected_generation' => 0,
            'expected_revision' => 1,
            'reason' => null,
        ])->assertConflict();
        $this
            ->postJson($endpoint . '/reset', [
                'expected_generation' => 0,
                'expected_revision' => null,
                'reason' => null,
            ])
            ->assertOk()
            ->assertJsonPath('kiosk.generation', 1);
        self::assertDatabaseCount('session_events', 0);

        $opened = $this
            ->postJson($endpoint . '/sessions', ['expected_generation' => 1])
            ->assertCreated()
            ->json();
        $id = $opened['session']['public_id'];
        $session = self::ORIGIN . '/console/sessions/' . $id;
        self::assertSame(['kiosk', 'session', 'registration', 'draft', 'response', 'event_seq'], array_keys($opened));
        self::assertSame(['generation', 'revision', 'screen', 'draft_seq', 'answered'], array_keys($opened['kiosk']));
        self::assertNull($opened['registration']);
        self::assertNull($opened['response']);
        self::assertSame(1, $opened['event_seq']);
        $tag = 'W/"' . self::STATION . '.2.1"';
        $this
            ->getJson($session . '/state')
            ->assertOk()
            ->assertHeader('ETag', $tag);
        $this
            ->getJson($session . '/state', ['If-None-Match' => $tag])
            ->assertStatus(304)
            ->assertHeader('Cache-Control', 'no-store, private');

        $this
            ->actingAs($other)
            ->getJson($session . '/state', ['If-None-Match' => $tag])
            ->assertNotFound();
        $this->getJson($session . '/draft')->assertNotFound();
        $this->postJson($session . '/screen', [
            'type' => 'welcome',
            'payload' => new stdClass(),
            'expected_revision' => 99,
            'reason' => null,
        ])->assertNotFound();
        $this
            ->postJson($endpoint . '/sessions', ['expected_generation' => 1])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION')
            ->assertJsonPath('error.snapshot.state', null)
            ->assertJsonPath('error.snapshot.workstation.active_session', [
                'public_id' => null,
                'revision' => null,
                'own' => false,
            ]);
        $this->postJson($endpoint . '/reset', [
            'expected_generation' => 0,
            'expected_revision' => null,
            'reason' => null,
        ])->assertForbidden();
        $this->postJson($endpoint . '/takeover', [
            'expected_generation' => 2,
            'expected_revision' => 1,
            'reason' => 'Sample',
        ])->assertForbidden();
        $this->postJson($session . '/end', ['expected_revision' => 1, 'reason' => null])->assertNotFound();

        $this
            ->actingAs($admin)
            ->getJson($session . '/state')
            ->assertOk();
        $this
            ->postJson($session . '/end', ['expected_revision' => 99, 'reason' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $this
            ->postJson($endpoint . '/takeover', [
                'expected_generation' => 2,
                'expected_revision' => 2,
                'reason' => 'Sample handover',
            ])
            ->assertConflict()
            ->assertJsonPath('error.snapshot.state.session.public_id', $id);
        $replacement = $this
            ->postJson($endpoint . '/takeover', [
                'expected_generation' => 2,
                'expected_revision' => 1,
                'reason' => 'Sample handover',
            ])
            ->assertCreated()
            ->assertJsonPath('session.generation', 3)
            ->assertJsonPath('session.employee_public_id', strtoupper($admin->public_id));
        $this
            ->getJson($session . '/state')
            ->assertOk()
            ->assertJsonPath('session.end_reason', 'takeover')
            ->assertJsonPath('session.revision', 2);
        self::assertDatabaseHas('audit_events', ['action' => 'session.takeover', 'reason' => 'admin_intervention']);
        self::assertStringNotContainsString('Sample handover', json_encode(
            DB::table('audit_events')->get(),
            JSON_THROW_ON_ERROR,
        ));

        $this
            ->postJson($endpoint . '/reset', ['expected_generation' => 3, 'expected_revision' => 1, 'reason' => null])
            ->assertOk()
            ->assertJsonPath('kiosk.generation', 4);
        self::assertDatabaseHas('session_events', ['type' => 'workstation.reset', 'seq' => 3]);
        self::assertDatabaseCount('service_sessions', 2);
        $this
            ->postJson($endpoint . '/takeover', [
                'expected_generation' => 4,
                'expected_revision' => 1,
                'reason' => 'Sample',
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
        $this
            ->postJson(self::ORIGIN . '/console/sessions/' . $replacement->json('session.public_id') . '/end', [
                'expected_revision' => 2,
                'reason' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-TRANSITION');
    }

    public function test_kiosk_heartbeats_and_stable_idle_etag(): void
    {
        $token = $this->device(self::STATION);
        $this->getJson(self::ORIGIN . '/kiosk/state')->assertUnauthorized();
        $this->withCookie(Devices::COOKIE, $token);
        $endpoint = self::ORIGIN . '/kiosk/state';
        $tag = 'W/"' . self::STATION . '.0.0"';
        $this->getJson($endpoint)->assertOk()->assertHeader('ETag', $tag)->assertExactJson($this->idle(0));
        $this->travel(4)->seconds();
        $this->getJson($endpoint, ['If-None-Match' => $tag])->assertStatus(304);
        self::assertDatabaseHas('workstations', ['last_seen_at' => '2026-12-02 14:20:12']);
        $this->travel(1)->seconds();
        $this->getJson($endpoint, ['If-None-Match' => $tag])->assertStatus(304);
        self::assertDatabaseHas('workstations', ['last_seen_at' => '2026-12-02 14:20:17']);
        $staff = User::factory()->create();
        $this
            ->actingAs($staff)
            ->getJson(self::ORIGIN . '/console/workstations')
            ->assertJsonPath('0.presence', 'online');
        $this->travel(6)->seconds();
        $this->getJson(self::ORIGIN . '/console/workstations')->assertJsonPath('0.presence', 'stale');
        $this->travel(25)->seconds();
        $this->getJson(self::ORIGIN . '/console/workstations')->assertJsonPath('0.presence', 'offline');
        DB::table('workstations')->update(['device_expires_at' => '2026-12-02 14:20:48']);
        $this->getJson($endpoint, ['If-None-Match' => $tag])->assertUnauthorized();
    }

    public function test_battery_reports_share_the_heartbeat_throttle_and_do_not_change_state_or_log(): void
    {
        $endpoint = self::ORIGIN . '/kiosk/state';
        $tag = 'W/"' . self::STATION . '.0.0"';
        $log = tempnam(sys_get_temp_dir(), 'tds-battery-log-');
        self::assertIsString($log);
        config(['logging.channels.security.handler_with.stream' => $log]);
        Log::forgetChannel('security');

        try {
            $token = $this->device(self::STATION);
            $this->getJson($endpoint, ['TDS-Kiosk-Battery' => '100;charging'])->assertUnauthorized();
            $this->withCookie(Devices::COOKIE, $token);
            $this->travel(4)->seconds();
            $this
                ->getJson($endpoint, ['TDS-Kiosk-Battery' => '100;charging'])
                ->assertOk()
                ->assertExactJson($this->idle(0));
            self::assertDatabaseHas('workstations', self::NO_BATTERY);

            $this->travel(1)->seconds();
            $this
                ->getJson($endpoint, ['TDS-Kiosk-Battery' => '100;charging', 'If-None-Match' => $tag])
                ->assertStatus(304)
                ->assertHeader('ETag', $tag)
                ->assertNoContent(304);
            $report = [
                'battery_level' => 100,
                'battery_charging' => 1,
                'battery_reported_at' => '2026-12-02 14:20:17',
            ];
            self::assertDatabaseHas('workstations', [...$report, 'last_seen_at' => '2026-12-02 14:20:17']);

            foreach ([
                '00;charging',
                '101;charging',
                '-1;charging',
                ' 9;charging',
                "9;charging\n",
                '9;Charging',
                '9;discharging, 34;charging',
                ['9;charging', '34;charging'],
                null,
            ] as $invalid) {
                $this->travel(5)->seconds();
                $headers = $invalid === null ? [] : ['TDS-Kiosk-Battery' => $invalid];
                $this->getJson($endpoint, $headers)->assertOk()->assertHeader('ETag', $tag);
                self::assertDatabaseHas('workstations', $report);
            }
            self::assertDatabaseHas('workstations', [...$report, 'last_seen_at' => '2026-12-02 14:21:02']);

            $this->travel(5)->seconds();
            $this->getJson($endpoint, ['TDS-Kiosk-Battery' => '0;discharging'])->assertOk()->assertHeader('ETag', $tag);
            self::assertDatabaseHas('workstations', ['battery_level' => 0, 'battery_charging' => 0]);
            self::assertSame('', file_get_contents($log));
            self::assertDatabaseCount('audit_events', 0);
        } finally {
            Log::forgetChannel('security');
            unlink($log);
        }
    }

    public function test_console_battery_requires_a_recent_report_and_current_pairing_and_presence(): void
    {
        $kiosk = self::ORIGIN . '/kiosk/state';
        $console = self::ORIGIN . '/console/workstations';
        $token = $this->device(self::STATION);
        $this->getJson($console)->assertUnauthorized();
        $this->withCookie(Devices::COOKIE, $token)->actingAs(User::factory()->create());
        $this->getJson($console)->assertOk()->assertJsonPath('0.battery', null);
        $this->travel(5)->seconds();
        $this->getJson($kiosk, ['TDS-Kiosk-Battery' => '20;discharging'])->assertOk();
        $battery = ['level' => 20, 'charging' => false];
        $this->getJson($console)->assertJsonPath('0.presence', 'online')->assertJsonPath('0.battery', $battery);
        $this->travel(6)->seconds();
        $this->getJson($console)->assertJsonPath('0.presence', 'stale')->assertJsonPath('0.battery', $battery);
        $this->travel(25)->seconds();
        $this->getJson($console)->assertJsonPath('0.presence', 'offline')->assertJsonPath('0.battery', null);

        $this->travel(29)->seconds();
        $this->getJson($kiosk)->assertOk();
        $this->getJson($console)->assertJsonPath('0.battery', $battery);
        $this->travel(1)->seconds();
        $this->getJson($console)->assertJsonPath('0.presence', 'online')->assertJsonPath('0.battery', null);

        $this->travel(4)->seconds();
        $this->getJson($kiosk, ['TDS-Kiosk-Battery' => '21;charging'])->assertOk();
        $this->getJson($console)->assertJsonPath('0.battery', ['level' => 21, 'charging' => true]);
        DB::table('workstations')->update(['device_expires_at' => '2026-12-02 14:21:22']);
        $this
            ->getJson($console)
            ->assertJsonPath('0.presence', 'online')
            ->assertJsonPath('0.paired', false)
            ->assertJsonPath('0.battery', null);
    }

    public function test_device_revoked_during_snapshot_cannot_receive_an_authenticated_304(): void
    {
        $employee = User::factory()->create();
        $this->open($employee, self::STATION);
        $token = $this->device(self::STATION);
        $revokedDuringRead = false;
        DB::listen(static function (QueryExecuted $event) use (&$revokedDuringRead): void {
            if (!$revokedDuringRead && str_starts_with($event->sql, 'select * from "service_sessions"')) {
                $revokedDuringRead = true;
                DB::table('workstations')
                    ->where('public_id', self::STATION)
                    ->update([
                        'device_token_hash' => null,
                        'paired_at' => null,
                        'device_expires_at' => null,
                    ]);
            }
        });
        $this
            ->withCookie(Devices::COOKIE, $token)
            ->getJson(self::ORIGIN . '/kiosk/state', ['If-None-Match' => 'W/"' . self::STATION . '.1.1"'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'E-AUTH')
            ->assertJsonMissingPath('error.snapshot');
        self::assertTrue($revokedDuringRead);
    }

    public function test_manual_drafts_and_response_replay_use_only_the_calling_device_screen_and_generation(): void
    {
        $employee = User::factory()->create();
        $this->station(self::OTHER);
        $first = $this->open($employee, self::STATION);
        $second = $this->open($employee, self::OTHER);
        $firstPath = self::ORIGIN . '/console/sessions/' . $first['session']['public_id'];
        $info = $this
            ->present($first, 'info_request', [
                'heading' => ['zh' => '演示', 'en' => 'Sample'],
                'prefill' => ['name' => null, 'phone' => null],
            ])
            ->assertOk()
            ->json();
        $id = $info['kiosk']['screen']['screen_id'];
        $path = self::ORIGIN . '/kiosk/screens/' . $id;
        $key = 'FICTIONAL_REQUEST_01';
        $input = [
            'type' => 'info_request',
            'origin' => 'manual',
            'action' => 'submit_info',
            'expected_revision' => 2,
            'values' => ['name' => ' Sample Visitor ', 'phone' => ' 555-0100 '],
        ];
        $draft = [
            'type' => 'info_request',
            'origin' => 'manual',
            'seq' => 3,
            'values' => ['name' => 'Sample', 'phone' => null],
        ];
        $this->putJson($path . '/draft', $draft)->assertUnauthorized();
        $this->postJson($path . '/response', $input, ['Idempotency-Key' => $key])->assertUnauthorized();

        $token = $this->device(self::STATION);
        $otherToken = $this->device(self::OTHER);
        $this
            ->withCookie(Devices::COOKIE, $otherToken)
            ->postJson($path . '/response', $input, ['Idempotency-Key' => $key])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN')
            ->assertJsonPath('error.snapshot.screen.screen_id', $second['kiosk']['screen']['screen_id']);
        self::assertDatabaseCount('idempotency_keys', 0);

        $this
            ->withCookie(Devices::COOKIE, $token)
            ->putJson($path . '/draft', $draft)
            ->assertOk()
            ->assertExactJson(['draft_seq' => 3]);
        $this
            ->putJson($path . '/draft', $draft)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-DRAFT-SEQ')
            ->assertJsonPath('error.snapshot.draft_seq', 3);
        $this
            ->getJson($firstPath . '/draft')
            ->assertOk()
            ->assertExactJson([
                'screen_id' => $id,
                'draft_seq' => 3,
                'draft' => array_diff_key($draft, ['seq' => true]),
            ]);
        $this
            ->getJson(self::ORIGIN . '/kiosk/state')
            ->assertJsonPath('draft_seq', 3)
            ->assertJsonPath('revision', 2)
            ->assertJsonPath('answered', false)
            ->assertJsonMissingPath('draft');

        $this
            ->postJson($path . '/response', $input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('Idempotency-Key');
        self::assertDatabaseCount('idempotency_keys', 0);
        $stale = $input;
        $stale['expected_revision'] = 1;
        $staleHeaders = ['Idempotency-Key' => 'FICTIONAL_STALE_0001'];
        $this
            ->postJson($path . '/response', $stale, $staleHeaders)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION')
            ->assertJsonPath('error.snapshot.revision', 2);
        $headers = ['Idempotency-Key' => $key];
        $accepted = $this
            ->postJson($path . '/response', $input, $headers)
            ->assertOk()
            ->assertJsonPath('revision', 3)
            ->assertJsonPath('answered', true);
        $this
            ->postJson($path . '/response', $input, $headers)
            ->assertOk()
            ->assertExactJson($accepted->json());
        $this
            ->postJson($path . '/response', $stale, $staleHeaders)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-REVISION')
            ->assertJsonPath('error.snapshot.revision', 3);
        $input['values']['name'] = 'Different Sample';
        $this
            ->postJson($path . '/response', $input, $headers)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'E-IDEMP-MISMATCH');
        $this
            ->putJson($path . '/draft', [...$draft, 'seq' => 4])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');
        $lease = DB::table('idempotency_keys')->where('key', $key)->first();
        self::assertSame(1, $lease->scope_version);
        self::assertSame($id, $lease->resource_public_id);
        self::assertSame(self::STATION, $lease->principal_id);
        self::assertStringNotContainsString('Sample Visitor', $lease->response);
        self::assertSame(1, DB::table('session_events')->where('type', 'kiosk.response')->count());

        $latest = $this->present(
            ['session' => ['public_id' => $first['session']['public_id'], 'revision' => 3]],
            'welcome',
            new stdClass(),
        )->assertOk();
        $latest
            ->assertJsonPath('response.value.values.name', 'Sample Visitor')
            ->assertJsonPath('draft.draft', null)
            ->assertJsonPath('kiosk.draft_seq', 0);
        $replacement = $latest->json('kiosk.screen.screen_id');
        $this
            ->postJson($path . '/response', $input, $headers)
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN')
            ->assertJsonPath('error.snapshot.screen.screen_id', $replacement)
            ->assertJsonMissingPath('error.snapshot.response');
        $this->postJson($firstPath . '/end', ['expected_revision' => 4, 'reason' => null])->assertOk();
        $this
            ->postJson($path . '/response', $input, $headers)
            ->assertConflict()
            ->assertJsonPath('error.snapshot.generation', 2)
            ->assertJsonPath('error.snapshot.screen.type', 'welcome')
            ->assertJsonMissingPath('error.snapshot.revision');
    }

    public function test_confirmation_records_one_response_and_display_only_screens_reject_it(): void
    {
        $employee = User::factory()->create();
        $session = $this->open($employee, self::STATION);
        $this->withCookie(Devices::COOKIE, $this->device(self::STATION));
        $fields = [
            'heading' => ['zh' => '示例确认', 'en' => 'Sample confirmation'],
            'body' => ['zh' => '请确认内容。', 'en' => 'Please confirm.'],
        ];
        $presented = $this->present($session, 'confirmation', $fields)->assertOk()->json();
        $response = static fn(array $snapshot): string => (
            self::ORIGIN . '/kiosk/screens/' . $snapshot['kiosk']['screen']['screen_id'] . '/response'
        );
        $inputs = [
            'origin' => 'manual',
            'type' => 'confirmation',
            'action' => 'request_correction',
            'expected_revision' => 2,
        ];
        $this->postJson($response($presented), $inputs, [
            'Idempotency-Key' => '01K00DE0000000000000000010',
        ])->assertOk()->assertJsonPath('revision', 3);
        $this
            ->postJson(
                $response($presented),
                [...$inputs, 'expected_revision' => 3],
                ['Idempotency-Key' => '01K00DE0000000000000000011'],
            )
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');
        $endpoint = self::ORIGIN . '/console/sessions/' . $session['session']['public_id'] . '/state';
        $this->getJson($endpoint)->assertJsonPath('response.value.action', 'request_correction');
        $next = $this->present($presented, 'completion', $fields);
        $next->assertConflict()->assertJsonPath('error.code', 'E-STALE-REVISION');
        $presented['session']['revision'] = 3;
        $completed = $this->present($presented, 'completion', $fields)->assertOk()->json();
        $this
            ->postJson(
                $response($completed),
                [...$inputs, 'expected_revision' => 4],
                ['Idempotency-Key' => '01K00DE0000000000000000012'],
            )
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');
        self::assertSame(1, DB::table('session_events')->where('type', 'kiosk.response')->count());
    }

    public function test_strict_request_dtos_reject_invalid_keys_duplicates_and_discriminators(): void
    {
        $employee = User::factory()->create();
        $session = $this->open($employee, self::STATION);
        $url = self::ORIGIN . '/console/sessions/' . $session['session']['public_id'] . '/screen';
        foreach ([
            '{"expected_revision":1,"expected_revision":1,"reason":null,"type":"welcome","payload":{}}',
            '{"expected_revision":1,"reason":null,"type":"text","payload":{"heading":{"zh":"a","\\u007ah":"b","en":"example"},"body":{"zh":"a","en":"b"}}}',
            '{"expected_revision":1,"reason":null,"type":"welcome","payload":[]}',
            '{"expected_revision":9007199254740992,"reason":null,"type":"welcome","payload":{}}',
            '{"expected_revision":1.0,"reason":null,"type":"welcome","payload":{}}',
            '{"expected_revision":1,"type":"welcome","payload":{}}',
            '{"expected_revision":1,"reason":null,"type":"signature","payload":{}}',
            '{"expected_revision":1,"reason":null,"type":"welcome","payload":{"title":"invalid"}}',
            "{\"expected_revision\":1,\"reason\":\"\xff\",\"type\":\"welcome\",\"payload\":{}}",
        ] as $body) {
            $this
                ->call(
                    'POST',
                    $url,
                    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                    content: $body,
                )
                ->assertUnprocessable()
                ->assertJsonStructure(['message', 'errors']);
        }
        $this->post($url, ['type' => 'welcome'])->assertStatus(415);
        $this
            ->present($session, 'text', [
                'heading' => ['zh' => ' 示例 ', 'en' => ' "sample": { } '],
                'body' => ['zh' => "第一行\n第二行", 'en' => 'Sample text'],
            ])
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.heading.en', '"sample": { }');
        self::assertDatabaseCount('session_events', 2);
    }

    public function test_cross_browser_csrf_and_device_authentication_are_independent(): void
    {
        $this->app->detectEnvironment(static fn(): string => 'local');
        $url = self::ORIGIN . '/kiosk/screens/' . self::ASSET . '/draft';
        $this->actingAs(User::factory()->create())->withSession(['_token' => 'employee-session-token']);
        $this->putJson($url, [], ['X-CSRF-TOKEN' => 'employee-session-token'])->assertUnauthorized();

        $this->withCookie(Devices::COOKIE, $this->device(self::STATION))->withSession([
            '_token' => 'device-session-token',
        ]);
        $this
            ->putJson($url, [], ['X-CSRF-TOKEN' => 'employee-session-token'])
            ->assertStatus(419)
            ->assertJsonPath('error.code', 'E-CSRF');
        $this
            ->putJson($url, [], ['X-CSRF-TOKEN' => 'device-session-token'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'E-STALE-SCREEN');
    }

    public function test_manual_file_authorization_is_exact_for_device_generation_slot_hash_and_range(): void
    {
        $this->station(self::OTHER);
        Storage::fake('local');
        $bytes = 'fictional document bytes';
        Storage::disk('local')->put('manual/sample.pdf', $bytes);
        DB::table('manual_assets')->insert([
            'public_id' => self::ASSET,
            'path' => 'manual/sample.pdf',
            'sha256' => hash('sha256', $bytes),
            'mime' => 'application/pdf',
            'pages' => 1,
        ]);
        $employee = User::factory()->create();
        $session = $this->open($employee, self::STATION);
        $grant = $this
            ->present($session, 'document', [
                'document_public_id' => self::ASSET,
                'title' => ['zh' => '演示 PDF', 'en' => 'Sample PDF'],
            ])
            ->assertOk()
            ->assertJsonPath('kiosk.screen.payload.documents', [self::ASSET])
            ->assertJsonMissingPath('kiosk.screen.payload.document.path')
            ->json();
        $path = self::ORIGIN . '/kiosk/documents/' . self::ASSET . '/files/';
        $url = $path . 'reviewed_pdf?generation=1';
        $this->getJson($url, ['Range' => 'bytes=0-2'])->assertUnauthorized();
        $this
            ->withCookie(Devices::COOKIE, $this->device(self::OTHER))
            ->getJson($url, ['Range' => 'bytes=999-'])
            ->assertNotFound();
        $this->withCookie(Devices::COOKIE, $this->device(self::STATION));
        $this->getJson($path . 'signed_pdf?generation=1')->assertNotFound();
        $this->getJson($path . 'image?generation=1')->assertNotFound();
        $this->getJson($path . 'reviewed_pdf')->assertNotFound();
        $this->getJson($path . 'reviewed_pdf?generation=0')->assertNotFound();
        $this->getJson($url . '&generation=1')->assertNotFound();
        $this->getJson($url, ['Range' => 'bytes=999-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */24');
        $response = $this
            ->get($url, ['Range' => 'bytes=0-8'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-8/24')
            ->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame('fictional', $response->streamedContent());
        self::assertSame('bytes', $this->get($url, ['Range' => 'bytes=-5'])->assertStatus(206)->streamedContent());
        self::assertSame(
            $bytes,
            $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->streamedContent(),
        );
        Storage::disk('local')->put('manual/sample.pdf', 'mismatched bytes');
        $this->getJson($url)->assertNotFound();
        Storage::disk('local')->put('manual/sample.pdf', $bytes);
        $this->postJson(self::ORIGIN . '/console/sessions/' . $grant['session']['public_id'] . '/end', [
            'expected_revision' => 2,
            'reason' => null,
        ])->assertOk();
        $this->getJson($url, ['Range' => 'bytes=0-2', 'If-None-Match' => '*'])->assertNotFound();
    }

    public function test_staff_manual_assets_require_owner_or_admin_current_approved_snapshot_and_exact_slot(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $admin = User::factory()->create(['role' => StaffRole::Admin]);
        $this->station(self::OTHER);
        $unrelated = $this->open($owner, self::OTHER);
        $session = $this->open($owner, self::STATION);
        $path = self::ORIGIN . '/console/sessions/' . $session['session']['public_id'];
        $assets = $path . '/assets/';
        $pdf = '%PDF fictional manual';
        $image = 'fictional image bytes';
        Storage::fake('local');
        Storage::disk('local')->put('manual/sample.pdf', $pdf);
        Storage::disk('local')->put('manual/sample.png', $image);
        DB::table('manual_assets')->insert([
            [
                'public_id' => self::ASSET,
                'path' => 'manual/sample.pdf',
                'sha256' => hash('sha256', $pdf),
                'mime' => 'application/pdf',
                'pages' => 1,
            ],
            [
                'public_id' => self::OTHER,
                'path' => 'manual/sample.png',
                'sha256' => hash('sha256', $image),
                'mime' => 'image/png',
                'pages' => null,
            ],
        ]);
        $this->get($assets . 'reviewed_pdf')->assertNotFound();
        $shown = $this
            ->present($session, 'document', [
                'document_public_id' => self::ASSET,
                'title' => ['zh' => '演示 PDF', 'en' => 'Sample PDF'],
            ])
            ->assertOk()
            ->json();

        $range = ['Range' => 'bytes=0-3'];
        self::assertSame(
            '%PDF',
            $this
                ->get($assets . 'reviewed_pdf', $range)
                ->assertStatus(206)
                ->assertHeader('Cache-Control', 'no-store, private')
                ->streamedContent(),
        );
        $this->get($assets . 'reviewed_pdf', ['Range' => 'bytes=9000-'])->assertStatus(416);
        $this->get($assets . 'image')->assertNotFound();
        $this->get($assets . 'signed_pdf')->assertNotFound();
        $this->get(
            self::ORIGIN . '/console/sessions/' . $unrelated['session']['public_id'] . '/assets/reviewed_pdf',
        )->assertNotFound();

        $this
            ->actingAs($other)
            ->get($assets . 'reviewed_pdf', $range)
            ->assertNotFound();
        Auth::forgetGuards();
        $this
            ->withCookie(Devices::COOKIE, $this->device(self::STATION))
            ->get($assets . 'reviewed_pdf', $range)
            ->assertNotFound();
        $this->actingAs($admin);
        self::assertSame(
            $pdf,
            $this
                ->get($assets . 'reviewed_pdf')
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->streamedContent(),
        );

        $this->actingAs($owner);
        $next = $this
            ->present($shown, 'document', [
                'document_public_id' => self::OTHER,
                'title' => ['zh' => '演示图片', 'en' => 'Sample image'],
            ])
            ->assertOk()
            ->json();
        $this->get($assets . 'reviewed_pdf')->assertNotFound();
        self::assertSame(
            $image,
            $this
                ->get($assets . 'image')
                ->assertOk()
                ->assertHeader('Content-Type', 'image/png')
                ->streamedContent(),
        );
        $this->postJson($path . '/end', [
            'expected_revision' => $next['session']['revision'],
            'reason' => null,
        ])->assertOk();
        $this->get($assets . 'image')->assertOk();
        DB::table('manual_assets')->where('public_id', self::OTHER)->delete();
        $this->get($assets . 'image')->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function open(User $staff, string $station): array
    {
        return $this
            ->actingAs($staff)
            ->postJson(self::ORIGIN . '/console/workstations/' . $station . '/sessions', ['expected_generation' => 0])
            ->assertCreated()
            ->json();
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed>|stdClass $payload
     */
    private function present(array $state, string $type, array|stdClass $payload): TestResponse
    {
        return $this->postJson(self::ORIGIN . '/console/sessions/' . $state['session']['public_id'] . '/screen', [
            'expected_revision' => $state['session']['revision'],
            'reason' => null,
            'type' => $type,
            'payload' => $payload,
        ]);
    }

    private function station(string $id): void
    {
        DB::table('workstations')->insert([
            'public_id' => $id,
            'name' => 'Sample counter',
            'generation_changed_at' => '2026-12-02 14:20:12',
        ]);
    }

    private function device(string $id): string
    {
        $token = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(random_bytes(32)));
        DB::table('workstations')
            ->where('public_id', $id)
            ->update([
                'device_token_hash' => hash('sha256', $token),
                'paired_at' => '2026-12-02 14:20:12',
                'device_expires_at' => '2027-12-02 14:20:12',
                'last_seen_at' => '2026-12-02 14:20:12',
            ]);

        return $token;
    }

    /** @return array<string, mixed> */
    private function idle(int $generation): array
    {
        return [
            'generation' => $generation,
            'screen' => [
                'screen_id' => self::STATION,
                'type' => 'welcome',
                'origin' => 'manual',
                'payload' => [],
                'presented_at' => '2026-12-02 14:20:12',
            ],
        ];
    }
}
