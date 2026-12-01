<?php

use App\Models\User;

it('does not expose a public registration page', function (): void {
    $this->get('/register')->assertNotFound();
});

it('does not let a visitor create an account', function (): void {
    $this->post('/register', [
        'name' => 'Fictional Staff',
        'email' => 'fictional@example.test',
        'password' => 'test-password',
        'password_confirmation' => 'test-password',
    ])->assertNotFound();

    $this->assertGuest();
    $this->assertDatabaseMissing(User::class, ['email' => 'fictional@example.test']);
});

it('does not expose disabled Fortify routes', function (string $method, string $path): void {
    $this->json($method, $path)->assertNotFound();
})->with([
    ['GET',  '/forgot-password'],
    ['POST', '/forgot-password'],
    ['GET',  '/reset-password/sample'],
    ['POST', '/reset-password'],
    ['GET',  '/two-factor-challenge'],
    ['POST', '/two-factor-challenge'],
    ['GET',  '/.well-known/passkey-endpoints'],
    ['GET',  '/passkeys/login/options'],
    ['POST', '/passkeys/login'],
]);
