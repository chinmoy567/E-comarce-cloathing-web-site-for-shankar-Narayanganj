<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Spec 01 acceptance criterion 11 (11-security-hardening.md §11.5).
it('sets the security headers on every response', function () {
    $response = $this->getJson('/api/health');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'self'")
        ->toContain("frame-ancestors 'none'")
        ->toContain("object-src 'none'")
        ->toMatch("#script-src 'self' 'nonce-[A-Za-z0-9]+' https://connect\\.facebook\\.net#")
        ->not->toContain('unsafe-eval');
});

it('also sets them on error responses', function () {
    $response = $this->getJson('/api/nope');

    $response->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Security-Policy'))->not->toBeNull();
});

it('does not send HSTS outside production', function () {
    $this->getJson('/api/health')->assertHeaderMissing('Strict-Transport-Security');
});

// Step 24 decision: the Meta Pixel's own error beacon (an image from connect.facebook.net) stays blocked. Tracking goes to
// www.facebook.com/tr, which img-src allows; the beacon is Meta diagnostics only, so widening img-src buys nothing.
it('allows the Pixel tracking image but not connect.facebook.net as an image source', function () {
    $csp = $this->getJson('/api/health')->headers->get('Content-Security-Policy');

    preg_match('/img-src ([^;]+)/', $csp, $m);
    expect($m[1])->toContain('https://www.facebook.com')->not->toContain('connect.facebook.net');
});
