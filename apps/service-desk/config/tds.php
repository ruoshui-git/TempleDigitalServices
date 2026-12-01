<?php

return [
    'demo' => env('APP_DEMO', false),
    'demo_password' => env('TDS_DEMO_PASSWORD'),
    'version' => env('TDS_BUILD_VERSION'),
    'frankenphp_version' => env('TDS_FRANKENPHP_VERSION'),
    'peer_session_cookie' => env('TDS_PEER_SESSION_COOKIE', '__Host-tds_cc'),
    'frame_origins' => env('TDS_KIOSK_FRAME_ORIGINS', ''),
    'member_origins' => env('TDS_MEMBER_ORIGINS', ''),
];
