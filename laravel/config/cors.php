<?php

/*
| Same-origin only (11-security-hardening.md §11.5). The storefront, back-office and
| JSON endpoints share one origin, so no path and no other origin is allowed.
*/

return [
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
