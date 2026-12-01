<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="csp-nonce" nonce="{{ Vite::cspNonce() }}">
        <meta name="display-timezone" content="{{ config('app.display_timezone') }}">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ __('Check Collect') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <script data-page="app" type="application/json" nonce="{{ Vite::cspNonce() }}">{!! json_encode($page, JSON_HEX_TAG | JSON_THROW_ON_ERROR) !!}</script><div id="app"></div>
    </body>
</html>
