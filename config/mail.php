<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'smtp'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "log", "array"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => (int) env('MAIL_TIMEOUT', 15),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
            'stream' => [
                'ssl' => [
                    'allow_self_signed' => (bool) env('MAIL_ALLOW_INSECURE_TLS', false),
                    'verify_peer' => ! (bool) env('MAIL_ALLOW_INSECURE_TLS', false),
                    'verify_peer_name' => ! (bool) env('MAIL_ALLOW_INSECURE_TLS', false),
                    'peer_name' => env('MAIL_PEER_NAME', null) ?: null,
                    'SNI_enabled' => true,
                ],
            ],
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'EduGames.uz')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Global Return-Path
    |--------------------------------------------------------------------------
    |
    | The envelope sender every bounce is returned to. Pointing it at a mailbox
    | the feedback handler owns keeps delivery reports out of the human inbox
    | they would otherwise land in. Unset keeps the From address as the envelope
    | sender, which is the previous behaviour. It must stay on the From address'
    | domain: DMARC is published with strict SPF alignment.
    |
    */

    'return_path' => [
        'address' => env('MAIL_RETURN_PATH_ADDRESS') ?: null,
        'name' => null,
    ],

];
