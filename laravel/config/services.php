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

    'agent' => [
        'url' => env('AGENT_URL', 'http://127.0.0.1:8090'),
        // Shared secret. Must match AGENT_API_KEY in the agent's own .env.
        // Empty on both sides means the agent serves without a key and warns at
        // startup — see docs/SECURITY-RUNBOOK.md for the rollout ordering.
        'key' => env('AGENT_API_KEY'),
    ],

    'dev' => [
        'email' => env('DEV_EMAIL'),
        'password_hash' => env('DEV_PASSWORD_HASH'),
        // The panel's routes are not registered at all unless this is true, so
        // /dev/* is a genuine 404 rather than a 403 that confirms it exists.
        'panel_enabled' => (bool) env('DEV_PANEL_ENABLED', false),
        // Comma-separated addresses; empty means no address restriction.
        'allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DEV_PANEL_ALLOWLIST', ''))
        ))),
        'idle_minutes' => (int) env('DEV_PANEL_IDLE_MINUTES', 30),
    ],

    'imap' => [
        'host' => env('IMAP_HOST'),
        'port' => env('IMAP_PORT', 993),
        'username' => env('IMAP_USER'),
        'password' => env('IMAP_PASSWORD'),
    ],

    'mailer_configured' => env('MAIL_MAILER') === 'smtp',

];
