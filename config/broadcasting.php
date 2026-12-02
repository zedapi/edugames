<?php

$broadcastToInt = static function (mixed $value, int $default): int {
    if ($value === null || $value === '') {
        return $default;
    }

    return (int) $value;
};

$reverbPublishScheme = env('REVERB_PUBLISH_SCHEME', env('REVERB_SCHEME', 'https'));

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    |
    | This option controls the default broadcaster that will be used by the
    | framework when an event needs to be broadcast. You may set this to
    | any of the connections defined in the "connections" array below.
    |
    | Supported: "reverb", "log", "null"
    |
    */

    'default' => env('BROADCAST_CONNECTION', 'reverb'),

    /*
    |--------------------------------------------------------------------------
    | Broadcast Connections
    |--------------------------------------------------------------------------
    |
    | Here you may define the broadcast connections used by this application.
    |
    */

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_PUBLISH_HOST', env('REVERB_HOST')),
                'port' => $broadcastToInt(env('REVERB_PUBLISH_PORT', env('REVERB_PORT', 443)), 443),
                'scheme' => $reverbPublishScheme,
                'useTLS' => $reverbPublishScheme === 'https',
                'path' => env('REVERB_SERVER_PATH', ''),
            ],
            'client' => [
                'host' => env('REVERB_HOST'),
                'port' => $broadcastToInt(env('REVERB_PORT', 443), 443),
                'scheme' => env('REVERB_SCHEME', 'https'),
                'path' => env('REVERB_SERVER_PATH', ''),
            ],
            'client_options' => [
                // Guzzle client options: https://docs.guzzlephp.org/en/stable/request-options.html
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
