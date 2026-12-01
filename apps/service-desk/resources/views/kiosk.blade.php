<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="csp-nonce" nonce="{{ Vite::cspNonce() }}">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('desk.kiosk') }}</title>
        @vite(['resources/css/app.css', 'resources/js/kiosk.ts'])
    </head>
    <body class="font-sans antialiased">
        <div id="kiosk"></div>
    </body>
</html>
