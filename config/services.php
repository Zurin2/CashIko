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

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],

    'assistant' => [
        'url' => env('ASSISTANT_URL'),
        'key' => env('ASSISTANT_KEY'),
        'model' => env('ASSISTANT_MODEL', 'gpt-4o-mini'),
    ],

    /*
     * PayMongo checkout. `mode` stays "mock" until live keys are configured;
     * the gateway and webhook already speak the real event shape, so switching
     * is an env change plus the create-checkout HTTP call.
     */
    'paymongo' => [
        'mode' => env('PAYMONGO_MODE', 'mock'),
        'public_key' => env('PAYMONGO_PUBLIC_KEY'),
        'secret_key' => env('PAYMONGO_SECRET_KEY'),
        'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET'),
    ],

    /*
     * Developer panel credentials. Never committed: set the two env vars on
     * the host, then run `php artisan superadmin:create` once. The command is
     * idempotent, so re-running it resets the password.
     */
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'key' => env('SUPERADMIN_PASSWORD'),
    ],

];
