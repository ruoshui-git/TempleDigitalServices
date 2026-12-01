<?php

use App\Enums\StaffRole;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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
    $cookie = $response->getCookie('__Host-tds_cc', false);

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

it('requires HTTPS based on the matched route middleware before serving staff content', function (): void {
    Route::get('/s/staff-transport-smoke', static fn() => response()->noContent());

    $this->get('https://localhost/s/staff-transport-smoke')->assertNoContent();
    $this->get('http://localhost/s/staff-transport-smoke?source=smoke')->assertStatus(308)->assertHeader(
        'Location',
        'https://localhost/s/staff-transport-smoke?source=smoke',
    );
    $this
        ->get('http://localhost/login')
        ->assertStatus(308)
        ->assertHeader('Location', 'https://localhost/login')
        ->assertCookieMissing('__Host-tds_cc');
    $this->post('http://localhost/login')->assertNotFound()->assertCookieMissing('__Host-tds_cc');
});

it('keeps the member smoke outside the session and requires the member request contract for writes', function (): void {
    config(['tds.demo' => true]);
    $this
        ->withUnencryptedCookie('__Host-tds_cc', 'fictional-session')
        ->get('http://localhost/s/')
        ->assertOk()
        ->assertViewIs('member.smoke')
        ->assertHeaderMissing('X-CSRF-TOKEN')
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertCookieMissing('__Host-tds_cc');

    config(['tds.member_origins' => 'https://member.example.test']);
    Route::post('/s/write-smoke', static fn(Request $request) => response()->json([
        'session' => $request->hasSession(),
    ]))->middleware('member');

    $headers = ['Origin' => 'https://member.example.test', 'X-TDS-Client' => '1'];
    $this->postJson('/s/write-smoke', [], ['Origin' => $headers['Origin']])->assertForbidden();
    $this->postJson('/s/write-smoke', [], [...$headers, 'Origin' => 'https://wrong.example.test'])->assertForbidden();
    $this->post('/s/write-smoke', [], $headers)->assertStatus(415);
    $this
        ->postJson('http://localhost/s/write-smoke', [], $headers)
        ->assertOk()
        ->assertExactJson(['session' => false])
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertCookieMissing('__Host-tds_cc');
});

it('rejects demo seeding outside an opted-in local or demo environment', function (): void {
    config(['tds.demo' => true, 'tds.demo_password' => 'fictional-seeder-test-input']);
    expect(static fn() => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class);

    $this->app->detectEnvironment(static fn(): string => 'local');
    config(['tds.demo' => false]);
    expect(static fn() => app(DemoSeeder::class)->run())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('users', 0);
});

it('provisions each fictional staff role once when demo seeding is explicitly enabled', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'demo');
    config(['tds.demo' => true, 'tds.demo_password' => 'fictional-seeder-test-input']);
    $this->seed(DemoSeeder::class)->seed(DemoSeeder::class);

    $this->assertDatabaseCount('users', count(StaffRole::cases()));
    foreach (StaffRole::cases() as $role) {
        $user = User::query()
            ->where('email', $role->value . '@cc.example.test')
            ->sole();
        expect($user->role)->toBe($role)->and($user->hasVerifiedEmail())->toBeTrue();
    }
});

it('keeps Inertia request recording disabled even in local demo development', function (): void {
    $this->app->detectEnvironment(static fn(): string => 'local');
    expect(DevTools::enabled())->toBeFalse();
    $this->get('/login')->assertOk()->assertHeaderMissing('X-Inertia-DevTools-Id');
});
