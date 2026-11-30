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
        'large_body_paths' => [
            // Image uploads (spec 06). The reorder and alt-text routes keep the 100 KB limit.
            'admin/catalogue/products/*/images',
            'admin/catalogue/categories/*/image',
            // CMS banner and hero images (spec 17).
            'admin/homepage/images',
            // bKash payment screenshot (spec 11).
            'api/orders/*/payment-submission',
        ],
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

    // Spec 09: server-side cart. The quantity bound (1-99) is also a database CHECK, so it is not configurable.
    'cart' => [
        'cookie_days' => (int) env('CART_COOKIE_DAYS', 30),
        'abandon_after_days' => (int) env('CART_ABANDON_AFTER_DAYS', 30),
        'delete_after_days' => (int) env('CART_DELETE_AFTER_DAYS', 90),
        'wishlist_page_limit' => (int) env('WISHLIST_LIMIT', 100),
    ],

    'password' => [
        'min_length' => (int) env('PASSWORD_MIN_LENGTH', 12),
    ],

    // Spec 08 / 02-customer §2.5: email one-time codes. Every number is env-driven.
    'otp' => [
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
        'max_requests' => (int) env('OTP_MAX_REQUESTS', 3),
        'request_window_minutes' => (int) env('OTP_REQUEST_WINDOW_MINUTES', 15),
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        'email_link_hours' => (int) env('EMAIL_VERIFY_TTL_HOURS', 24),
    ],

    'admin' => [
        // Idle expiry is SESSION_LIFETIME; this is the absolute limit since login.
        'session_absolute_minutes' => (int) env('ADMIN_SESSION_ABSOLUTE_MINUTES', 10080),
    ],

    /*
    | Spec 04: rate limits (11-security-hardening §11.3). Every number is env-driven.
    | max = attempts per `minutes` for one account/identifier; ip_max = attempts per
    | `minutes` from one source IP across identifiers. backoff = after a limit is hit the
    | lockout doubles for each consecutive hit (reset on success), up to backoff_max_minutes.
    */
    'rate_limits' => [
        'backoff_max_minutes' => (int) env('RL_BACKOFF_MAX_MINUTES', 60),

        'customer-login' => ['max' => (int) env('RL_CUSTOMER_LOGIN_MAX', 5), 'ip_max' => (int) env('RL_CUSTOMER_LOGIN_IP_MAX', 20), 'minutes' => (int) env('RL_CUSTOMER_LOGIN_MINUTES', 15), 'backoff' => true],
        'admin-login' => ['max' => (int) env('RL_ADMIN_LOGIN_MAX', 5), 'ip_max' => (int) env('RL_ADMIN_LOGIN_IP_MAX', 20), 'minutes' => (int) env('RL_ADMIN_LOGIN_MINUTES', 15), 'backoff' => true],
        'otp-request' => ['max' => (int) env('RL_OTP_REQUEST_MAX', 3), 'ip_max' => (int) env('RL_OTP_REQUEST_IP_MAX', 10), 'minutes' => (int) env('RL_OTP_REQUEST_MINUTES', 15)],
        'otp-verify' => ['max' => (int) env('RL_OTP_VERIFY_MAX', 5), 'ip_max' => (int) env('RL_OTP_VERIFY_IP_MAX', 20), 'minutes' => (int) env('RL_OTP_VERIFY_MINUTES', 15)],
        'registration' => ['ip_max' => (int) env('RL_REGISTRATION_MAX', 5), 'minutes' => (int) env('RL_REGISTRATION_MINUTES', 60)],
        'guest-order-lookup' => ['max' => (int) env('RL_GUEST_LOOKUP_MAX', 5), 'ip_max' => (int) env('RL_GUEST_LOOKUP_IP_MAX', 20), 'minutes' => (int) env('RL_GUEST_LOOKUP_MINUTES', 15), 'backoff' => true, 'lockout_minutes' => (int) env('RL_GUEST_LOOKUP_LOCKOUT_MINUTES', 30)],
        'track-order' => ['max' => (int) env('RL_TRACK_ORDER_MAX', 10), 'ip_max' => (int) env('RL_TRACK_ORDER_IP_MAX', 30), 'minutes' => (int) env('RL_TRACK_ORDER_MINUTES', 15)],
        'coupon-validate' => ['max' => (int) env('RL_COUPON_VALIDATE_MAX', 10), 'ip_max' => (int) env('RL_COUPON_VALIDATE_IP_MAX', 30), 'minutes' => (int) env('RL_COUPON_VALIDATE_MINUTES', 10)],
        'payment-submission' => ['max' => (int) env('RL_PAYMENT_SUBMISSION_MAX', 8), 'ip_max' => (int) env('RL_PAYMENT_SUBMISSION_IP_MAX', 30), 'minutes' => (int) env('RL_PAYMENT_SUBMISSION_MINUTES', 15)],
        'risk-check' => ['max' => (int) env('RL_RISK_CHECK_MAX', 3), 'ip_max' => (int) env('RL_RISK_CHECK_ACTOR_MAX', 20), 'minutes' => (int) env('RL_RISK_CHECK_MINUTES', 15)],
        'auth-ceiling' => ['max' => (int) env('RL_AUTH_CEILING_MAX', 100), 'minutes' => 1],
        'public-ceiling' => ['ip_max' => (int) env('RL_PUBLIC_CEILING_MAX', 60), 'minutes' => 1],
    ],

    /*
    | Spec 06: uploaded images. Every file is re-encoded to WebP (EXIF dropped), so these
    | numbers bound what is stored, not just what is accepted.
    */
    'storage' => [
        // 5 MB before re-encoding (11-security-hardening §11.4 / §11.6).
        'max_upload_bytes' => (int) env('UPLOAD_MAX_BYTES', 5 * 1024 * 1024),
        'max_dimension' => (int) env('UPLOAD_MAX_DIMENSION', 2000),
        'webp_quality' => (int) env('UPLOAD_WEBP_QUALITY', 82),
        // Extra widths written for srcset on the public disk (only those smaller than the image).
        'responsive_widths' => [400, 800, 1200],
        'max_images_per_product' => (int) env('PRODUCT_IMAGE_LIMIT', 10),
        // How long a signed link to a private file (a payment screenshot) works.
        'private_url_ttl_seconds' => (int) env('PAYMENT_PROOF_URL_TTL_SEC', 120),
    ],

    /*
    | Spec 11: checkout. The bKash merchant number is a public payment instruction (customers must see it to pay),
    | but it has no default: an unset number disables bKash instead of showing a wrong one.
    */
    'checkout' => [
        'bkash_merchant_number' => env('BKASH_MERCHANT_NUMBER'),
        'cod_enabled' => (bool) env('CHECKOUT_COD_ENABLED', true),
        // A guest's last placed order stays readable on the confirmation page for this long (same session only).
        'confirmation_minutes' => (int) env('CHECKOUT_CONFIRMATION_MINUTES', 60),
    ],

    /*
    | Spec 13: back-office orders. Unconfirmed orders older than this many hours appear in the "Stale unconfirmed"
    | view (03-payment-order 3.4). It only filters the list: nothing is ever cancelled automatically.
    */
    'orders' => [
        'stale_hours' => (int) env('STALE_ORDER_HOURS', 24),
    ],

    /*
    | Spec 14: courier shipments. A CREATING row older than creating_timeout_minutes means the process died
    | mid-call, so it is recovered to CREATION_FAILED (outcome unknown). The weight is the fallback when a
    | product has none (04-courier 4.2). call_timeout is the limit for ONE provider call; it stays well below
    | max_execution_time (30 s) because Pathao needs a token call before the order call.
    */
    // Spec 16: the risk-check call is bounded well below PHP's max_execution_time.
    'risk_check' => [
        'timeout_seconds' => (int) env('RISK_CHECK_TIMEOUT_SECONDS', 8),
    ],

    'courier' => [
        'default_parcel_weight_grams' => (int) env('DEFAULT_PARCEL_WEIGHT_GRAMS', 500),
        'creating_timeout_minutes' => (int) env('SHIPMENT_CREATING_TIMEOUT_MINUTES', 10),
        'call_timeout_seconds' => (int) env('COURIER_CALL_TIMEOUT_SECONDS', 12),
        // Spec 15: one polling run looks at this many parcels, and a shipment is refreshed from its courier at most once
        // per TTL however many visitors ask (the public Track Order page cannot hammer a provider, 04-courier 4.16).
        'poll_batch_size' => (int) env('COURIER_POLL_BATCH_SIZE', 25),
        'track_refresh_ttl_seconds' => (int) env('TRACK_REFRESH_TTL_SECONDS', 300),
    ],

    /*
    | Spec 20: back-office reports. A report always has a bounded date range (11-security-hardening §11.4), exports are
    | built by the queue (never inside a request), and the download link is short-lived.
    */
    'reports' => [
        'max_range_days' => (int) env('REPORT_MAX_RANGE_DAYS', 366),
        'export_max_rows' => (int) env('REPORT_EXPORT_MAX_ROWS', 50000),
        'export_url_ttl_seconds' => (int) env('REPORT_EXPORT_URL_TTL_SEC', 300),
        'top_coupons_limit' => 20,
        // Unfinished (pending or processing) exports one admin may have at a time.
        'max_open_exports' => (int) env('REPORT_EXPORT_MAX_OPEN', 3),
        // reports:refresh recomputes this many recent Dhaka days (idempotent), so a late cancellation is picked up.
        'refresh_window_days' => (int) env('REPORT_REFRESH_WINDOW_DAYS', 35),
        'timezone' => 'Asia/Dhaka',
    ],

    // Spec 23 O-5: proxies whose X-Forwarded-* headers are believed. Comma-separated IPs/CIDRs, or * (only when the
    // origin accepts traffic from Cloudflare alone). Empty trusts none, so rate limits see the proxy's IP.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    'pagination' => [
        'default_page_size' => 20,
        'max_page_size' => 100,
    ],

    // Spec 23 §10 / O-7: 14 daily copies kept on the server, plus one copy off the server.
    'backup' => [
        // The Laravel disk the dumps and archives are written to (private: never web-served).
        'disk' => 'private',
        'directory' => 'backups',
        'keep_database' => (int) env('BACKUP_KEEP_DATABASE', 14),
        'keep_files' => (int) env('BACKUP_KEEP_FILES', 8),
        // Full path to the dump binary. Empty means "mysqldump" from PATH.
        'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH'),
        'dump_timeout' => (int) env('BACKUP_DUMP_TIMEOUT', 300),
        // Name of a disk in config/filesystems.php (an sftp or s3 disk). Empty = no off-server copy.
        'offsite_disk' => env('BACKUP_OFFSITE_DISK'),
        'offsite_directory' => env('BACKUP_OFFSITE_DIRECTORY', 'frabrilike'),
        'timezone' => 'Asia/Dhaka',
    ],
];
