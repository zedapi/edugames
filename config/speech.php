<?php

return [
    'enabled' => filter_var(env('SPEECH_ENABLED', false), FILTER_VALIDATE_BOOL),

    'key' => env('SPEECH_KEY'),
    'mint_url' => env('SPEECH_MINT_URL', 'http://127.0.0.1:8770/v1/tokens'),
    'mint_timeout_ms' => (int) env('SPEECH_MINT_TIMEOUT_MS', 1500),
    'token_ttl_seconds' => (int) env('SPEECH_TOKEN_TTL_SECONDS', 300),

    'socket_origin' => env('SPEECH_SOCKET_ORIGIN', ''),
    'socket_path' => env('SPEECH_SOCKET_PATH', '/speech/v1/stt/live'),
    'speech_path' => env('SPEECH_SPEAK_PATH', '/speech/v1/tts'),
    'voice' => env('SPEECH_VOICE', 'uz-m1'),

    /*
     * A language is offered only once it carries its own matcher rule set and its own
     * measured agreement rate; an unmeasured one would paint a correct reading red-free
     * but silent.
     */
    'languages' => array_values(array_filter(array_map(
        static fn ($code): string => strtolower(trim((string) $code)),
        explode(',', (string) env('SPEECH_LANGUAGES', 'uz')),
    ))),

    'daily_seconds_per_reader' => (int) env('SPEECH_DAILY_SECONDS_PER_READER', 1800),

    'page_byte_budget' => (int) env('SPEECH_PAGE_BYTE_BUDGET', 1572864),

    'matcher' => [
        'window' => 4,
        'span' => 3,
        'ratio' => 0.75,
        'stem_floor' => 4,
        'reanchor_after' => 3,
        'anchor' => 2,
    ],
];
