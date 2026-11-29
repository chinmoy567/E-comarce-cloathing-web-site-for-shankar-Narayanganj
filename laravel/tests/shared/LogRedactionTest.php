<?php

use App\Logging\RedactSecrets;

// Spec 01 assumption 3 (11-security-hardening.md §11.9: never log secrets).
it('redacts credential-like context keys at any depth', function () {
    $redacted = RedactSecrets::redact([
        'password' => 'hunter2',
        'order' => 'EHX4JK',
        'request' => ['headers' => ['Authorization' => 'Bearer abc', 'accept' => 'json'], 'access_token' => 't'],
        'api_key' => 'k',
    ]);

    expect($redacted)->toBe([
        'password' => '[REDACTED]',
        'order' => 'EHX4JK',
        'request' => ['headers' => ['Authorization' => '[REDACTED]', 'accept' => 'json'], 'access_token' => '[REDACTED]'],
        'api_key' => '[REDACTED]',
    ]);
});
