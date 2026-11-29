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

    'pagination' => [
        'default_page_size' => 20,
        'max_page_size' => 100,
    ],
];
