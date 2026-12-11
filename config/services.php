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

    /** Optional. When it is on, ticket and device details are sent to this service. Any that works like OpenAI's will do. */
    'ai' => [
        'enabled' => (bool) env('AI_ENABLED', false),
        'key' => env('AI_API_KEY'),
        'base_url' => rtrim(env('AI_BASE_URL', 'https://openrouter.ai/api/v1'), '/'),
        'model' => env('AI_MODEL', 'openai/gpt-4o-mini'),
        'companies' => true, // May companies use "Improve with AI"?
        'instructions' => null,
        'daily_check' => (bool) env('AI_DAILY_CHECK', true),
        'check_at' => '07:00',
    ],

    /** Our Cloudflare account, for every company's domains and tunnels. Read only. */
    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        // Optional fallback group/channel chat ID (e.g. -1001234567890) for team-wide urgent alerts.
        'group_chat_id' => env('TELEGRAM_GROUP_CHAT_ID'),
    ],

    /** The inbox our staff read and answer. */
    'resend' => [
        'inbox' => env('RESEND_INBOX', '410d3aee-3973-41f3-8fd2-97fde694f9a6'),
    ],

    /** Lets a push to GitHub update the server. Set up with: sudo ./deploy.sh auto-update */
    'github' => [
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
        // Where deploy.sh and the app leave notes for each other.
        'updates' => env('UPDATES_PATH', storage_path('app')),
        'note' => env('UPDATES_PATH', storage_path('app')).'/update-requested',
    ],

    /** Text messages to Philippine mobile numbers, for paging. */
    'semaphore' => [
        'key' => env('SEMAPHORE_API_KEY'),
        // Must be registered with Semaphore first. Empty uses the account's default.
        'sender' => env('SEMAPHORE_SENDER_NAME'),
    ],

    /** The free app that rings our phones. Can be our own server instead. */
    'ntfy' => [
        'url' => rtrim(env('NTFY_URL', 'https://ntfy.sh'), '/'),
    ],

];
