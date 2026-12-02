<?php

$reverbToInt = static function (mixed $value, int $default): int {
    if ($value === null || $value === '') {
        return $default;
    }

    return (int) $value;
};

$reverbToNullableInt = static function (mixed $value): ?int {
    if ($value === null || $value === '') {
        return null;
    }

    return (int) $value;
};

$reverbAppUrl = (string) env('APP_URL', 'http://localhost');
$reverbPublicAppUrl = (string) env('PUBLIC_APP_URL', '');
$reverbAllowedOriginsEnv = (string) env('REVERB_ALLOWED_ORIGINS', '');
$reverbAppHost = strtolower((string) parse_url($reverbAppUrl, PHP_URL_HOST));
$reverbIsLoopbackApp = in_array($reverbAppHost, ['localhost', '127.0.0.1', '::1'], true);

$reverbAllowedOrigins = [];
$reverbOriginSources = array_filter([
    $reverbAllowedOriginsEnv,
    $reverbIsLoopbackApp ? '' : $reverbPublicAppUrl,
    $reverbAppUrl,
]);

foreach ($reverbOriginSources as $originSource) {
    foreach (explode(',', $originSource) as $origin) {
        $origin = trim($origin);

        if ($origin === '') {
            continue;
        }

        if ($origin === '*') {
            $reverbAllowedOrigins[] = $origin;

            continue;
        }

        $host = parse_url(
            str_contains($origin, '://') ? $origin : 'http://'.$origin,
            PHP_URL_HOST
        );

        $host = strtolower((string) ($host ?: $origin));

        $reverbAllowedOrigins[] = $host;

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $reverbAllowedOrigins = [
                ...$reverbAllowedOrigins,
                'localhost',
                '127.0.0.1',
                '::1',
            ];
        }
    }
}

$reverbAllowedOrigins = array_values(array_unique($reverbAllowedOrigins));

return [

    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [

        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => $reverbToInt(env('REVERB_SERVER_PORT', 8080), 8080),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => $reverbToInt(env('REVERB_MAX_REQUEST_SIZE', 10_000), 10_000),
            'scaling' => [
                'enabled' => env('REVERB_SCALING_ENABLED', false),
                'channel' => env('REVERB_SCALING_CHANNEL', 'reverb'),
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => $reverbToInt(env('REDIS_PORT', 6379), 6379),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => $reverbToInt(env('REDIS_DB', 0), 0),
                    'timeout' => $reverbToInt(env('REDIS_TIMEOUT', 60), 60),
                ],
            ],
            'pulse_ingest_interval' => $reverbToInt(env('REVERB_PULSE_INGEST_INTERVAL', 15), 15),
            'telescope_ingest_interval' => $reverbToInt(env('REVERB_TELESCOPE_INGEST_INTERVAL', 15), 15),
        ],

    ],

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => $reverbToInt(env('REVERB_PORT', 443), 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                    'path' => env('REVERB_SERVER_PATH', ''),
                ],
                'allowed_origins' => $reverbAllowedOrigins,
                'ping_interval' => $reverbToInt(env('REVERB_APP_PING_INTERVAL', 60), 60),
                'activity_timeout' => $reverbToInt(env('REVERB_APP_ACTIVITY_TIMEOUT', 30), 30),
                // Committed rather than host-only, an empty value meaning no ceiling at
                // all. It counts the connections subscribed to a channel, not the open
                // sockets (vendor Protocols/Pusher/Managers/ArrayChannelManager.php),
                // so it bounds the subscription table, not the socket table.
                'max_connections' => $reverbToNullableInt(env('REVERB_APP_MAX_CONNECTIONS', 3000)),
                'max_message_size' => $reverbToInt(env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000), 10_000),
                'accept_client_events_from' => env('REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM', 'none'),
                'rate_limiting' => [
                    'enabled' => env('REVERB_APP_RATE_LIMITING_ENABLED', true),
                    'max_attempts' => $reverbToInt(env('REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS', 60), 60),
                    'decay_seconds' => $reverbToInt(env('REVERB_APP_RATE_LIMIT_DECAY_SECONDS', 60), 60),
                    'terminate_on_limit' => env('REVERB_APP_RATE_LIMIT_TERMINATE', true),
                ],
            ],
        ],

    ],

];
