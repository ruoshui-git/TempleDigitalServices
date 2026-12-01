<?php

namespace App\Http\Controllers;

use App\Support\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocaleController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::enum(Locale::class)],
        ]);

        return back(status: 303)
            ->withCookie(cookie(
                name: Locale::COOKIE,
                value: $validated['locale'],
                minutes: 60 * 24 * 365,
                path: '/',
                domain: '',
                secure: $request->isSecure(),
                httpOnly: true,
                sameSite: 'lax',
            ));
    }
}
