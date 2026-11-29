<?php

use App\Exceptions\Upstream;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\Http;

// Spec 04 acceptance 13, 14 and test 11 (security skill §6, SSRF).
beforeEach(function () {
    config([
        'services.outbound_hosts' => ['api.pathao.example'],
        'services.outbound_resolve' => ['api.pathao.example' => ['203.0.113.10']],
    ]);
});

it('calls an allowlisted https host (acceptance 13)', function () {
    Http::fake(['https://api.pathao.example/*' => Http::response(['ok' => true])]);

    $response = SafeHttp::client('https://api.pathao.example/v1/ping')->get('https://api.pathao.example/v1/ping');

    expect($response->json('ok'))->toBeTrue();
});

it('refuses the cloud metadata address, loopback and private ranges', function (string $url) {
    config(['services.outbound_hosts' => ['169.254.169.254', '127.0.0.1', '10.0.0.5', '192.168.1.1']]);

    SafeHttp::assertAllowed($url);
})->with([
    'metadata' => 'https://169.254.169.254/latest/meta-data',
    'loopback' => 'https://127.0.0.1/admin',
    'private' => 'https://10.0.0.5/',
    'lan' => 'https://192.168.1.1/',
])->throws(Upstream::class);

it('refuses a host that is not on the allowlist', function () {
    SafeHttp::assertAllowed('https://evil.example/steal');
})->throws(Upstream::class);

it('refuses plain http, embedded credentials, a missing host and other schemes', function (string $url) {
    SafeHttp::assertAllowed($url);
})->with([
    'http' => 'http://api.pathao.example/x',
    'credentials' => 'https://user:pw@api.pathao.example/x',
    'no host' => 'https:///x',
    'ftp' => 'ftp://api.pathao.example/x',
])->throws(Upstream::class);

it('refuses an allowlisted name that resolves to a private address (DNS rebinding)', function () {
    config(['services.outbound_resolve' => ['api.pathao.example' => ['203.0.113.10', '10.0.0.7']]]);

    SafeHttp::assertAllowed('https://api.pathao.example/x');
})->throws(Upstream::class);

it('does not follow redirects, so an off-allowlist target is never reached', function () {
    Http::fake(['https://api.pathao.example/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);

    $response = SafeHttp::client('https://api.pathao.example/x')->get('https://api.pathao.example/x');

    expect($response->status())->toBe(302);
    Http::assertSentCount(1);
});

it('sets timeouts well below the documented max_execution_time (acceptance 14)', function () {
    $ini = parse_ini_file(public_path('.user.ini'));

    expect(SafeHttp::CONNECT_TIMEOUT)->toBeLessThan(SafeHttp::TIMEOUT)
        ->and(SafeHttp::TIMEOUT)->toBeLessThan((int) $ini['max_execution_time']);
});

it('treats private and reserved addresses as not public', function (string $ip, bool $public) {
    expect(SafeHttp::isPublic($ip))->toBe($public);
})->with([
    ['8.8.8.8', true], ['203.0.113.10', true],
    ['127.0.0.1', false], ['10.1.2.3', false], ['172.16.0.1', false], ['192.168.0.1', false], ['169.254.169.254', false], ['0.0.0.0', false], ['::1', false],
]);
