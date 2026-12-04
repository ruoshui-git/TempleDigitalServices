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

test('the public manifest is served without starting a session', function (): void {
    $response = $this
        ->get('https://desk.example.test/manifest.webmanifest')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/manifest+json')
        ->assertHeaderMissing('Set-Cookie');

    expect($response->baseResponse->getFile()->getContent())->toContain('"start_url": "/kiosk"');
});
