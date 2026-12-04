<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="csp-nonce" nonce="{{ Vite::cspNonce() }}">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#77481C">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="{{ __('desk.product_name') }}">
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="apple-touch-icon" href="/kiosk-icons/kiosk-192.png">
        <title>{{ __('desk.kiosk') }}</title>
        @vite(['resources/css/app.css', 'resources/js/kiosk.ts'])
    </head>
    <body class="font-sans antialiased">
        <div id="kiosk" class="kiosk-safe-area"></div>
    </body>
</html>
