<?php

return [
    'enabled' => filter_var(env('LIVE_BROADCAST_ENABLED', false), FILTER_VALIDATE_BOOL),

    'secret' => env('LIVE_BROADCAST_SECRET'),
    'internal_allowlist' => env('LIVE_INTERNAL_ALLOWLIST', ''),
    'control_url' => env('LIVE_CONTROL_URL', 'http://127.0.0.1:3401'),

    'page_hosts' => env('LIVE_PAGE_HOSTS', 'cdn.edugames.uz'),

    'durations' => [15, 30, 60],
    'default_duration' => 30,

    'ingest_urls' => [
        'rtmps://a.rtmps.youtube.com:443/live2',
        'rtmps://b.rtmps.youtube.com:443/live2',
    ],
];
