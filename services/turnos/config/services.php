<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'filacero_users' => [
        'base_url' => env('USUARIOS_INTERNAL_URL', env('INTERNAL_BASE_URL', 'http://127.0.0.1:8080')),
        'internal_key' => env('INTERNAL_KEY_TURNOS_USUARIOS'),
    ],

    'filacero_notifications' => [
        'base_url' => env('NOTIFICACIONES_INTERNAL_URL', env('INTERNAL_BASE_URL', 'http://127.0.0.1:8080')),
        'internal_key' => env('INTERNAL_KEY_TURNOS_NOTIFICACIONES'),
    ],

];
