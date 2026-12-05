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

    // Payments (docs/architecture/subscriptions.md § Payment architecture).
    // Sandbox: https://sandbox-api.iyzipay.com, production: https://api.iyzipay.com
    'iyzico' => [
        'api_key' => env('IYZICO_API_KEY'),
        'secret_key' => env('IYZICO_SECRET_KEY'),
        'base_url' => env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'),
    ],

    // Push notifications to paired phones (docs/architecture/notifications.md, FCM HTTP v1).
    // credentials: absolute path to the Firebase service account JSON, outside the repository.
    // Without both, push is skipped and devices still poll.
    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    // Google Ads tag on the marketing site only (App\Support\GoogleTag). Empty = no tag.
    // id: "AW-…" from Google Ads; signup_conversion: "AW-…/label" of the sign-up conversion.
    'google_ads' => [
        'id' => env('GOOGLE_ADS_ID'),
        'signup_conversion' => env('GOOGLE_ADS_SIGNUP_CONVERSION'),
    ],

];
