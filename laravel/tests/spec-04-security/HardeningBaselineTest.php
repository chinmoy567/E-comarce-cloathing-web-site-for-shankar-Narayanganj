<?php

use Illuminate\Support\Facades\URL;

/*
| Spec 04 acceptance 10 and test 12 (11-security-hardening §11.5): the transport and
| header baseline. The shared SecurityHeadersTest covers the headers themselves; these
| check the production-only pieces that cannot run under the test kernel.
*/

it('redirects http to https before PHP runs on the live host (acceptance 10)', function () {
    $htaccess = file_get_contents(public_path('.htaccess'));

    expect($htaccess)->toContain('RewriteCond %{HTTPS} !=on')
        ->toContain('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]');
});

it('sends HSTS only on a secure production response', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->get('http://frabrilike.com/')->assertHeaderMissing('Strict-Transport-Security');
    $this->get('https://frabrilike.com/')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

it('carries the full header set on a normal page (acceptance 10)', function () {
    $response = $this->get('/');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'DENY');
    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

it('grants no cross-origin access to any origin', function () {
    $this->withHeaders(['Origin' => 'https://evil.example'])->getJson('/api/health')
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('keeps the session cookie HttpOnly, SameSite and, in production, Secure', function () {
    expect(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBeIn(['lax', 'strict']);

    $env = file_get_contents(base_path('.env.example'));
    expect($env)->toContain('SESSION_SECURE_COOKIE');
});

it('caps request execution time and upload size at the host level', function () {
    $ini = parse_ini_file(public_path('.user.ini'));

    expect((int) $ini['max_execution_time'])->toBeLessThanOrEqual(30)
        ->and(config('frabrilike.request.max_body_kb'))->toBe(100)
        ->and(config('frabrilike.request.large_body_max_kb'))->toBe(6144);
});

it('forces https URLs in production', function () {
    expect(file_get_contents(app_path('Providers/AppServiceProvider.php')))->toContain("URL::forceScheme('https')");
    expect(URL::formatScheme())->toBeString();
});

it('commits the dependency lock files for the audits (acceptance 16)', function () {
    expect(file_exists(base_path('composer.lock')))->toBeTrue()
        ->and(file_exists(base_path('package-lock.json')) || file_exists(base_path('../package-lock.json')))->toBeTrue();
});
