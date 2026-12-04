<?php

use App\Enums\StaffRole;
use App\Models\User;
use App\Models\Workstation;
use App\ServiceDesk\DeskState;
use App\ServiceDesk\Devices;
use Inertia\Testing\AssertableInertia as Assert;

test('verified staff can view device setup without an audit write', function (StaffRole $role): void {
    $this->withoutVite();
    config([
        'app.url' => 'https://other.example.test',
        'tds.device_setup_url' => 'http://setup.example.test:8330/device-setup/',
        'tds.site_ca_sha256' => str_repeat('aB', 32),
    ]);

    $this
        ->actingAs(User::factory()->create(['role' => $role]))
        ->get('https://desk.example.test:8331/console/devices')
        ->assertOk()
        ->assertInertia(static fn(Assert $page): Assert => $page
            ->component('DeviceSetup')
            ->where('kiosk_url', 'https://desk.example.test:8331/kiosk')
            ->where('setup_url', 'http://setup.example.test:8330/device-setup/')
            ->where('ca_sha256', str_repeat('AB', 32)));

    $this->assertDatabaseCount('audit_events', 0);
})->with(StaffRole::cases());

test('device setup filters invalid or missing configuration independently', function (
    mixed $url,
    mixed $fingerprint,
    ?string $expectedUrl = null,
    ?string $expectedFingerprint = null,
): void {
    $this->withoutVite();
    config(['tds.device_setup_url' => $url, 'tds.site_ca_sha256' => $fingerprint]);

    $this
        ->actingAs(User::factory()->create())
        ->get('https://desk.example.test/console/devices')
        ->assertOk()
        ->assertInertia(
            static fn(Assert $page): Assert => $page
                ->component('DeviceSetup')
                ->where('kiosk_url', 'https://desk.example.test/kiosk')
                ->where('setup_url', $expectedUrl)
                ->where('ca_sha256', $expectedFingerprint),
        );
})->with([
    'unset' => [null, null],
    'relative and short' => ['/device-setup/', str_repeat('A', 63)],
    'insecure scheme and nonhex' => ['ftp://desk.example.test/device-setup/', str_repeat('G', 64)],
    'wrong path and whitespace' => ['https://desk.example.test/device-setup', str_repeat('A', 64) . "\n"],
    'userinfo' => ['https://fixture@desk.example.test/device-setup/', false],
    'malformed host' => ['https://desk.example.test\\@other.example.test/device-setup/', null],
    'only URL' => ['https://desk.example.test/device-setup/', null, 'https://desk.example.test/device-setup/'],
    'only fingerprint' => [null, str_repeat('a0', 32), null, str_repeat('A0', 32)],
]);

test('device setup denies guests, unverified staff and HTTP', function (): void {
    $this->get('https://desk.example.test/console/devices')->assertRedirectToRoute('login');
    $this
        ->actingAs(User::factory()->unverified()->create())
        ->get('https://desk.example.test/console/devices')
        ->assertRedirectToRoute('verification.notice');
    $this->actingAs(User::factory()->create())->get('http://desk.example.test/console/devices')->assertNotFound();
});

test('an active kiosk credential cannot access device setup', function (): void {
    $station = new Workstation();
    $station->name = 'Sample counter';
    $station->generation_changed_at = DeskState::now();
    $station->save();
    [, $token] = Devices::pair(Devices::issue($station)['code']);

    $this
        ->withCredentials()
        ->withCookie(Devices::COOKIE, $token)
        ->getJson('https://desk.example.test/kiosk/state')
        ->assertOk();
    $this->get('https://desk.example.test/console/devices')->assertRedirectToRoute('login');
});

test('the kiosk shell scopes the manifest and worker to the same origin', function (): void {
    $this->withoutVite();
    $response = $this->get('https://desk.example.test/kiosk')->assertOk();

    $response
        ->assertSee('href="/manifest.webmanifest"', false)
        ->assertSee('viewport-fit=cover', false)
        ->assertSee('apple-mobile-web-app-capable', false);
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("worker-src 'self';", "manifest-src 'self';")
        ->not->toContain("worker-src 'self' blob:");
});

test('kiosk web app files are public and served without cookies', function (string $path, string $type): void {
    $this
        ->get('http://desk.example.test/' . $path)
        ->assertOk()
        ->assertHeader('Content-Type', $type)
        ->assertHeaderMissing('Set-Cookie');
})->with([
    ['manifest.webmanifest',               'application/manifest+json'],
    ['kiosk-sw.js',                        'text/javascript; charset=UTF-8'],
    ['kiosk-offline.html',                 'text/html; charset=UTF-8'],
    ['kiosk-icons/kiosk-192.png',          'image/png'],
    ['kiosk-icons/kiosk-512.png',          'image/png'],
    ['kiosk-icons/kiosk-maskable-512.png', 'image/png'],
]);

test('only known kiosk icons are served', function (): void {
    $this->get('https://desk.example.test/kiosk-icons/missing.png')->assertNotFound();
});

test('the offline page policy allows its fixed inline script and styles', function (): void {
    $response = $this->get('https://desk.example.test/kiosk-offline.html')->assertOk();
    $html = $response->baseResponse->getFile()->getContent();
    $policy = $response->headers->get('Content-Security-Policy');
    foreach (['script', 'style'] as $tag) {
        expect(preg_match("~<{$tag}>(.*?)</{$tag}>~s", $html, $matches))->toBe(1);
        $hash = base64_encode(hash('sha256', $matches[1], true));
        expect($policy)->toContain("{$tag}-src 'sha256-{$hash}'");
    }
    expect($policy)->toContain("connect-src 'self'")->not->toContain("'unsafe-inline'");
});

test('the manifest points to the kiosk and its three public icons', function (): void {
    $response = $this->get('https://desk.example.test/manifest.webmanifest')->assertOk();

    $manifest = json_decode($response->baseResponse->getFile()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest)->toMatchArray([
        'name' => '服务台',
        'short_name' => '服务台',
        'lang' => 'zh-CN',
        'start_url' => '/kiosk',
        'scope' => '/kiosk',
        'display' => 'standalone',
    ]);
    expect(array_column($manifest['icons'], 'src'))->toBe([
        '/kiosk-icons/kiosk-192.png',
        '/kiosk-icons/kiosk-512.png',
        '/kiosk-icons/kiosk-maskable-512.png',
    ]);
    expect($manifest['icons'][2]['purpose'])->toBe('maskable');
});
