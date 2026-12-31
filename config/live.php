<?php

return [
    'enabled' => filter_var(env('LIVE_BROADCAST_ENABLED', false), FILTER_VALIDATE_BOOL),

    'secret' => env('LIVE_BROADCAST_SECRET'),
    'internal_allowlist' => env('LIVE_INTERNAL_ALLOWLIST', ''),
    'control_url' => env('LIVE_CONTROL_URL', 'http://127.0.0.1:3401'),

    'page_hosts' => env('LIVE_PAGE_HOSTS', 'cdn.edugames.uz'),

    'show_locales' => array_values(array_filter(array_map('trim', explode(',', (string) env('LIVE_SHOW_LOCALES', ''))))),
    'show_root' => base_path(),

    'durations' => [
        'room' => [15, 30, 60],
        'demo' => [15, 30, 60],
        'show' => [15, 30, 45],
    ],
    'default_duration' => 30,

    'ingest_urls' => [
        'rtmps://a.rtmps.youtube.com:443/live2',
        'rtmps://b.rtmps.youtube.com:443/live2',
    ],
];
