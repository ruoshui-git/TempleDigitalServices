<?php

use App\Enums\StaffRole;
use App\Models\AgreementDocument;
use App\Models\ManualAsset;
use App\Models\User;
use App\ServiceDesk\ExternalPresentation;
use App\ServiceDesk\ExternalSettings;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\DevTools\DevTools;

it('restricts staff routes by role', function (?StaffRole $role): void {
    if ($role !== null) {
        $this->actingAs(User::factory()->create(['role' => $role]));
    }

    $this->get('/dashboard')->assertStatus($role === null ? 302 : 200);
    $diagnostics = $this->get('/admin/diagnostics');
    $diagnostics->assertStatus(match ($role) {
        null => 302,
        StaffRole::Admin => 200,
        default => 403,
    });

    $this->get('/admin/audit')->assertStatus(match ($role) {
        null => 302,
        StaffRole::Admin => 200,
        default => 403,
    });
    if ($role === StaffRole::Admin) {
        $this->post('/admin/audit')->assertMethodNotAllowed();
    }

    if ($role === StaffRole::Admin) {
        $diagnostics
            ->assertJsonPath('checks.peer_cookie_distinct', true)
            ->assertJsonPath('checks.csp_on', true)
            ->assertJsonPath('sqlite', DB::scalar('SELECT sqlite_version()'))
            ->assertJsonPath('checks.sqlite_supported', true)
            ->assertJsonPath('migrations.pending', 0)
            ->assertJsonStructure(['version', 'php', 'extensions', 'frankenphp', 'checks', 'recent_errors']);
        expect($diagnostics->getContent())->not->toContain((string) config('app.key'));
    }
})->with(static fn() => [null, ...StaffRole::cases()]);

it('reports an SQLite runtime below 3.45 as unsupported', function (): void {
    $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
    DB::connection()
        ->getPdo()
        ->sqliteCreateFunction('sqlite_version', static fn(): string => '3.44.9', 0);
    try {
        $this
            ->getJson('/admin/diagnostics')
            ->assertOk()
            ->assertJsonPath('sqlite', '3.44.9')
            ->assertJsonPath('checks.sqlite_supported', false);
    } finally {
        // Restore the real version for other tests sharing the in-memory connection.
        $version = SQLite3::version()['versionString'];
        DB::connection()
            ->getPdo()
            ->sqliteCreateFunction('sqlite_version', static fn(): string => $version, 0);
    }
});

it('issues only its host-only secure session cookie with a 120 minute expiry', function (): void {
    $response = $this->get('https://localhost/login')->assertOk();
    $response->assertCookieMissing('XSRF-TOKEN');
    $cookie = $response->getCookie('__Host-tds_sd', false);

    expect($cookie)
        ->not
        ->toBeNull()
        ->and($cookie->getDomain())
        ->toBeNull()
        ->and($cookie->getPath())
        ->toBe('/')
        ->and($cookie->isSecure())
        ->toBeTrue()
        ->and($cookie->isHttpOnly())
        ->toBeTrue()
        ->and($cookie->getSameSite())
        ->toBe('lax')
        ->and($cookie->getMaxAge())
        ->toBeBetween(7195, 7200);
});

it('requires a session token regardless of the fetch-site hint', function (?string $fetchSite): void {
    $this->app->detectEnvironment(static fn(): string => 'local');

    Route::post('/csrf-smoke', static fn() => response()->noContent())->middleware('web');

    $headers = $fetchSite === null ? [] : ['Sec-Fetch-Site' => $fetchSite];
    $token = 'fictional-csrf-test-value';
    $this->withSession(['_token' => $token])->post('/csrf-smoke', [], $headers)->assertStatus(419);
    $this->post('/csrf-smoke', [], [...$headers, 'X-CSRF-TOKEN' => 'invalid-token'])->assertStatus(419);
    $this->post('/csrf-smoke', [], [...$headers, 'X-CSRF-TOKEN' => $token])->assertNoContent();
})->with([null, 'same-origin', 'same-site']);

it('rotates the csrf token when signing in and discards persistent login input', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'local');
    $user = User::factory()->create(['email' => 'login-smoke@example.test', 'remember_token' => null]);
    $token = 'fictional-login-token';

    $response = $this->withSession(['_token' => $token])->post(
        '/login',
        [
            'email' => $user->email,
            'password' => 'password',
            'remember' => true,
        ],
        ['X-CSRF-TOKEN' => $token],
    );

    $response->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    $response->assertCookieMissing(auth()->guard()->getRecallerName());
    expect($response->headers->get('X-CSRF-TOKEN'))
        ->not->toBeNull()
        ->not->toBe($token)->and($user->fresh()->getRawOriginal('remember_token'))->toBeNull();
});

it('enforces a fresh CSP nonce on the Inertia document and Vite scripts', function (): void {
    $first = $this->get('/login')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    $second = $this->get('/login')->assertOk();

    $csp = $first->headers->get('Content-Security-Policy');
    expect($csp)
        ->toContain("worker-src 'self' blob:", "frame-src 'none'", "frame-ancestors 'none'")
        ->and($second->headers->get('Content-Security-Policy'))
        ->not->toBe($csp);

    preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $policy);
    preg_match_all('/<script\b[^>]*>/', $first->getContent(), $scripts);

    expect($scripts[0])->not->toBeEmpty();
    foreach ($scripts[0] as $tag) {
        expect($tag)->toContain('nonce="' . $policy[1] . '"');
    }

    $this->get('/login', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json')),
    ])->assertHeader('Content-Security-Policy')->assertHeader('X-Inertia', 'true');
});

it('exposes a minimal health response without starting a session', function (): void {
    $health = $this->get('/up')->assertOk()->assertExactJson(['status' => 'ok']);
    expect($health->headers->getCookies())->toBeEmpty();
});

it('limits configured external frames to the kiosk document', function (): void {
    Route::get('/kiosk', static fn() => response('kiosk'));
    config(['tds.frame_origins' => 'https://form.example.test,https://rejected.example.test/path']);

    $kiosk = $this->get('/kiosk')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    expect($kiosk->headers->get('Content-Security-Policy'))
        ->toContain('frame-src https://form.example.test', "frame-ancestors 'self'")
        ->not->toContain('rejected.example.test');
    expect($this->get('/up')->headers->get('Content-Security-Policy'))->not->toContain('form.example.test');
});

it('rejects demo seeding outside an opted-in local or demo environment', function (): void {
    config(['tds.demo' => true, 'tds.demo_password' => 'fictional-seeder-test-input']);
    expect(static fn() => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class);

    $this->app->detectEnvironment(static fn(): string => 'local');
    config(['tds.demo' => false]);
    expect(static fn() => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('users', 0);
});

it('provisions the fictional accounts, approved assets and ended session history once', function (): void {
    $disk = Storage::fake('local');
    $this->app->detectEnvironment(static fn(): string => 'demo');
    $origin = ExternalPresentation::LIVE_ORIGIN;
    config([
        'tds.demo' => true,
        'tds.demo_password' => 'fictional-seeder-test-input',
        'tds.chmeetings_url' => $origin . '/TDS_FIXTURE_NOT_A_TENANT/forms/TDS_FIXTURE_NOT_A_FORM',
        'tds.frame_origins' => $origin,
    ]);
    $this->seed(DemoSeeder::class);
    $files = $disk->allFiles('demo');
    $this->seed(DemoSeeder::class);

    $this->assertDatabaseCount('users', count(StaffRole::cases()));
    foreach (StaffRole::cases() as $role) {
        $user = User::query()
            ->where('email', $role->value . '@sd.example.test')
            ->sole();
        expect($user->role)->toBe($role)->and($user->hasVerifiedEmail())->toBeTrue();
    }
    $this->assertDatabaseCount('workstations', 1);
    $this->assertDatabaseHas('workstations', ['active_session_id' => null, 'device_token_hash' => null]);
    $this->assertDatabaseCount('workstation_pairings', 0);
    $this->assertDatabaseCount('manual_assets', 2);
    expect(ManualAsset::query()->orderBy('mime')->pluck('mime')->all())->toBe(['application/pdf', 'image/png']);
    foreach (ManualAsset::all() as $asset) {
        expect(hash('sha256', $disk->get($asset->path)))->toBe($asset->sha256);
    }
    $this->assertDatabaseCount('service_sessions', 2);
    expect(DB::table('service_sessions')->distinct()->pluck('status')->all())->toBe(['ended']);
    $this->assertDatabaseHas('registrations', ['state' => 'completed', 'current_document_version' => 1]);
    $this->assertDatabaseHas('registrations', [
        'state' => 'cancelled',
        'cancel_reason' => __('desk.demo_cancel_reason'),
    ]);
    $document = AgreementDocument::query()->sole();
    expect($document->status->value)->toBe('signed');
    expect(hash('sha256', $disk->get($document->signed_pdf_path)))->toBe($document->signed_sha256);
    $this->assertDatabaseHas('signatures', [
        'document_id' => $document->id,
        'document_sha256' => $document->reviewed_sha256,
    ]);
    expect($disk->allFiles('demo'))->toBe($files);

    $this->assertDatabaseCount('external_apps', 2);
    $this->assertDatabaseHas('external_apps', [
        'key' => ExternalPresentation::LIVE_KEY,
        'url' => null,
        'origin' => null,
        'mode' => 'iframe',
        'status' => 'active',
    ]);
    expect(ExternalSettings::list(admin: false)[0])->toMatchArray(['status' => 'active', 'view_only' => true]);
    config(['tds.frame_origins' => '']);
    expect(ExternalSettings::list(admin: false)[0]['status'])->toBe('blocked');
    config(['tds.chmeetings_url' => null, 'tds.frame_origins' => $origin]);
    expect(ExternalSettings::list(admin: true)[0]['status'])->toBe('blocked');
});

it('keeps Inertia request recording disabled even in local demo development', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'local');
    expect(DevTools::enabled())->toBeFalse();
    $this->get('/login')->assertOk()->assertHeaderMissing('X-Inertia-DevTools-Id');
});
