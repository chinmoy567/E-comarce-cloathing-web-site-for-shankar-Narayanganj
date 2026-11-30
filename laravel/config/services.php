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

    // Spec 04: hosts SafeHttp may call (the providers' API hosts, comma separated, e.g.
    // "api-hermes.pathao.com,portal.packzy.com,graph.facebook.com"). Each provider spec adds its own.
    'outbound_hosts' => array_filter(array_map('trim', explode(',', (string) env('OUTBOUND_HOSTS', '')))),

    // Spec 14: courier providers. Credentials are read here from .env and nowhere else (04-courier 4.8);
    // they never reach a view, a response or a log line. A blank value means "not configured".
    'pathao' => [
        'base_url' => env('PATHAO_BASE_URL', 'https://api-hermes.pathao.com'),
        'client_id' => env('PATHAO_CLIENT_ID'),
        'client_secret' => env('PATHAO_CLIENT_SECRET'),
        'username' => env('PATHAO_USERNAME'),
        'password' => env('PATHAO_PASSWORD'),
        'store_id' => env('PATHAO_STORE_ID'),
    ],

    // Spec 16: courier-history risk check (09-fraud-risk-check §7.4). Server-side only; a blank key means "not configured".
    'bd_courier' => [
        'base_url' => env('BD_COURIER_BASE_URL', 'https://api.bdcourier.com'),
        'api_key' => env('BD_COURIER_API_KEY'),
    ],

    'steadfast' => [
        'base_url' => env('STEADFAST_BASE_URL', 'https://portal.packzy.com/api/v1'),
        'api_key' => env('STEADFAST_API_KEY'),
        'secret_key' => env('STEADFAST_SECRET_KEY'),
        // Used by the status webhook (spec 15), not by shipment creation.
        'webhook_token' => env('STEADFAST_WEBHOOK_TOKEN'),
    ],

    // Spec 18: Meta Conversions API. Tokens added in the admin Meta Tracking page are encrypted in the database; the
    // env pixel + token below are only the fallback when no pixel has been saved there. Server-side only.
    'meta' => [
        'base_url' => env('META_GRAPH_BASE_URL', 'https://graph.facebook.com'),
        // Meta retires Graph versions about two years after release; a bump is configuration, not code.
        'graph_version' => env('META_GRAPH_API_VERSION', 'v26.0'),
        'pixel_id' => env('META_PIXEL_ID'),
        'access_token' => env('META_CAPI_ACCESS_TOKEN'),
        'test_event_code' => env('META_TEST_EVENT_CODE'),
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

];
