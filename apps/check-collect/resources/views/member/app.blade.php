<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('security.member_title') }}</title>
        @vite(['resources/css/app.css', 'resources/js/member.ts'])
    </head>
    <body>
        <div id="member" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR) }}"></div>
        <noscript>{{ __('member.javascript') }}</noscript>
    </body>
</html>
