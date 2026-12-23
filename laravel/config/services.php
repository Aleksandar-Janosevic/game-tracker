<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'steamgriddb' => [
        'key' => env('STEAMGRIDDB_API_KEY'),
        'base_url' => env('STEAMGRIDDB_BASE_URL', 'https://www.steamgriddb.com/api/v2'),
        // Seconds. Ingestion must never hang on artwork, so keep these short.
        'connect_timeout' => (float) env('STEAMGRIDDB_CONNECT_TIMEOUT', 3),
        'timeout' => (float) env('STEAMGRIDDB_TIMEOUT', 6),
    ],

    'admin' => [
        // Email of the account that may open the admin panel (Nova) at /admin. Comma-separate several.
        // Empty means the admin panel is closed.
        'email' => env('ADMIN_EMAIL'),
    ],

    'tracker' => [
        // Shared secret friends type on the register form. Empty means registration is closed.
        'invite_code' => env('INVITE_CODE'),
        // Direct link to the latest game-tracker.exe release asset.
        'download_url' => env('TRACKER_DOWNLOAD_URL', 'https://github.com/OWNER/REPO/releases/latest/download/game-tracker.exe'),
    ],

];
