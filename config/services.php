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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    'intelligence' => [
        'base_url' => env('INTELLIGENCE_SERVICE_BASE_URL', 'http://127.0.0.1:8001'),
        'api_key' => env('INTELLIGENCE_SERVICE_API_KEY'),
        'connect_timeout' => (float) env('INTELLIGENCE_SERVICE_CONNECT_TIMEOUT', 2),
        'request_timeout' => (float) env('INTELLIGENCE_SERVICE_REQUEST_TIMEOUT', 12),
        'assistant_timezone' => 'Asia/Aden',
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'connect_timeout' => (float) env('TELEGRAM_CONNECT_TIMEOUT', 2),
        'request_timeout' => (float) env('TELEGRAM_REQUEST_TIMEOUT', 8),
    ],

];
