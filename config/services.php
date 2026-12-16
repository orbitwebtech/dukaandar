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

    // WhatsApp W1: Dukaandar's Meta app (a Tech Provider) and its Embedded Signup configuration (WhatsApp Business app
    // onboarding, coexistence). The WhatsApp integration stays hidden until app_id, app_secret and config_id are all set.
    // app_id, config_id and graph_version are public (the browser opens Meta's signup with them); the secret is not.
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'config_id' => env('META_CONFIG_ID'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        // WhatsApp W2: false (default) = a message is sent right after the page's response, in the same PHP process - no
        // queue worker needed (none runs in production). true = put on the queue (only where `queue:work` really runs).
        // Either way `php artisan whatsapp:send-pending` sends anything left waiting.
        'use_queue' => (bool) env('WHATSAPP_USE_QUEUE', false),
    ],

    // Review suggestion (user decision 2026-12-16): Google Gemini (free tier) writes the suggested review. Without a key the
    // order page's "Suggest a review" stays disabled - there is no other writer. The key is secret (server only).
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 15),
    ],

];
