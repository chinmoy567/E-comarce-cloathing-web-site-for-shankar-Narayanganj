<?php

/*
| Operational parameters. Every value is env-driven; later specs add their own
| sections here (rate limits, OTP TTL, courier poll batch, report caps, ...).
*/

return [
    // Identifies the deployed release; the health endpoint measures uptime from it.
    'release' => env('APP_RELEASE', 'dev'),

    'request' => [
        // 11-security-hardening.md §11.4: ordinary requests are capped at 100 KB.
        'max_body_kb' => (int) env('REQUEST_MAX_BODY_KB', 100),

        // Path patterns (Request::is syntax) with their own larger limit, e.g. uploads (spec 06).
        'large_body_paths' => [],
        'large_body_max_kb' => (int) env('REQUEST_LARGE_BODY_MAX_KB', 6144),
    ],

    // Spec 03: the one system Admin is seeded from these (never committed), and
    // every back-office password follows the same policy (11-security-hardening §11.7).
    'seed_admin' => [
        'user_id' => env('SEED_ADMIN_USER_ID'),
        'password' => env('SEED_ADMIN_PASSWORD'),
        // Only for admin:reset-password in a non-interactive shell; the command prompts when unset.
        'reset_password' => env('ADMIN_RESET_PASSWORD'),
    ],

    'password' => [
        'min_length' => (int) env('PASSWORD_MIN_LENGTH', 12),
    ],

    'admin' => [
        // Idle expiry is SESSION_LIFETIME; this is the absolute limit since login.
        'session_absolute_minutes' => (int) env('ADMIN_SESSION_ABSOLUTE_MINUTES', 10080),
    ],

    'pagination' => [
        'default_page_size' => 20,
        'max_page_size' => 100,
    ],
];
