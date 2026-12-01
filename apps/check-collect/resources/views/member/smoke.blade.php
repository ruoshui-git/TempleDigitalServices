<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('security.member_title') }}</title>
        @vite('resources/css/app.css')
    </head>
    <body>
        <main class="mx-auto max-w-[560px] p-6" data-tds-audience="member-mobile">
            <h1 class="font-semibold">{{ __('security.member_title') }}</h1>
            <p class="mt-4">{{ __('security.member_demo') }}</p>
        </main>
    </body>
</html>
