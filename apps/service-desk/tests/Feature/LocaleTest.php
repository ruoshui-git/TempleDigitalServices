<?php

use App\Support\Locale;
use Inertia\Testing\AssertableInertia as Assert;

it('renders Chinese by default and ignores unsupported cookie values', function (): void {
    $this
        ->get(route('login'))
        ->assertOk()
        ->assertSee('lang="zh-CN"', escape: false)
        ->assertInertia(static fn(Assert $page) => $page->where('locale', 'zh-CN'));

    $this
        ->withCookie(Locale::COOKIE, 'fr')
        ->get(route('login'))
        ->assertInertia(static fn(Assert $page) => $page->where('locale', 'zh-CN'));
});

it('persists the selected locale on subsequent requests', function (Locale $locale, string $message): void {
    $response = $this->from(route('login'))->post(route('locale.update'), [
        'locale' => $locale->value,
    ])->assertStatus(303)->assertRedirect(route('login'))->assertCookie(Locale::COOKIE, $locale->value);

    $cookie = $response->getCookie(Locale::COOKIE, decrypt: false);
    expect($cookie->isHttpOnly())->toBeTrue();

    $this
        ->withUnencryptedCookie(Locale::COOKIE, $cookie->getValue())
        ->get(route('login'))
        ->assertOk()
        ->assertSee('lang="' . $locale->value . '"', escape: false)
        ->assertInertia(static fn(Assert $page) => $page->where('locale', $locale->value));

    $this
        ->withCredentials()
        ->postJson(route('locale.update'), [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.locale.0', $message);
})->with([
    'English' => [Locale::English, 'The locale field is required.'],
    'Chinese' => [Locale::Chinese, '语言 不能为空。'],
]);

it('rejects unsupported or malformed values and preserves the preference', function (mixed $value): void {
    $this
        ->withCredentials()
        ->withCookie(Locale::COOKIE, 'en')
        ->postJson(route('locale.update'), [
            'locale' => $value,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('locale')
        ->assertCookieMissing(Locale::COOKIE);

    $this->get(route('login'))->assertInertia(static fn(Assert $page) => $page->where('locale', 'en'));
})->with(['fr', 'zh_CN', [['en']], null]);
