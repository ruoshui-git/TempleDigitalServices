<?php

return [
    'demo' => env('APP_DEMO', false),
    'demo_password' => env('TDS_DEMO_PASSWORD'),
    'version' => env('TDS_BUILD_VERSION'),
    'frankenphp_version' => env('TDS_FRANKENPHP_VERSION'),
    'chrome' => env('TDS_CHROME_PATH'),
    'font_regular' => env('TDS_FONT_REGULAR_PATH'),
    'font_bold' => env('TDS_FONT_BOLD_PATH'),
    'peer_session_cookie' => '__Host-tds_cc',
    'frame_origins' => env('TDS_KIOSK_FRAME_ORIGINS', ''),
    'member_origins' => env('TDS_MEMBER_ORIGINS', ''),
];
