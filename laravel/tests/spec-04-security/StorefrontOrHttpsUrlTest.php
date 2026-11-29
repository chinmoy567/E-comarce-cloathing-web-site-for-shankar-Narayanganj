<?php

use App\Rules\StorefrontOrHttpsUrl;

// Spec 04: the CTA link rule spec 17 uses (13-homepage-cms §13.13).
it('accepts a storefront path and an https link to the site', function (string $url) {
    expect(StorefrontOrHttpsUrl::passes($url))->toBeTrue();
})->with(['/', '/products/shirts?sort=new', 'https://frabrilike.com/sale']);

it('rejects script, data, protocol-relative, http and foreign links', function (string $url) {
    expect(StorefrontOrHttpsUrl::passes($url))->toBeFalse();
})->with([
    'javascript:alert(1)', 'data:text/html,x', '//evil.example/x', 'http://frabrilike.com/x',
    'https://evil.example/x', 'https://frabrilike.com@evil.example/x', '/\\evil.example', "/ok\nLocation: x", '', 'products',
]);

it('allows an extra https host only when configured', function () {
    expect(StorefrontOrHttpsUrl::passes('https://wa.me/8801700000000'))->toBeFalse();

    config(['site.cta_hosts' => ['wa.me']]);

    expect(StorefrontOrHttpsUrl::passes('https://wa.me/8801700000000'))->toBeTrue();
});
