<?php

return [
    'demo' => env('APP_DEMO', false),
    'demo_password' => env('TDS_DEMO_PASSWORD'),
    'version' => env('TDS_BUILD_VERSION'),
    'build_sha' => env('TDS_BUILD_SHA'),
    'frankenphp_version' => env('TDS_FRANKENPHP_VERSION'),
    'peer_session_cookie' => env('TDS_PEER_SESSION_COOKIE', '__Host-tds_cc'),
    'kiosk_origins' => env('TDS_KIOSK_ORIGINS', ''),
    'frame_origins' => env('TDS_KIOSK_FRAME_ORIGINS', ''),
    'device_setup_url' => env('TDS_DEVICE_SETUP_URL'),
    'site_ca_sha256' => env('TDS_SITE_CA_SHA256'),
    'chmeetings_url' => env('TDS_CHMEETINGS_URL'),
    'mock_form_origin' => env('TDS_MOCK_FORM_ORIGIN'),
    'member_origins' => env('TDS_MEMBER_ORIGINS', ''),
];
