<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Step 1 (<x-seo> placeholder); completed by spec 07.
it('puts the canonical URL on the canonical origin, not the request host', function () {
    config(['site.url' => 'https://frabrilike.com']);

    $this->get('http://staging.example.test/')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="https://frabrilike.com">', false)
        ->assertSee('<meta property="og:site_name" content="Frabrilike">', false)
        ->assertSee('<meta property="og:url" content="https://frabrilike.com">', false)
        ->assertSee('<meta name="description" content="Shop clothing and fashion at Frabrilike. Cash on delivery and fast delivery across Bangladesh.">', false)
        ->assertDontSee('rel="canonical" href="http://staging.example.test', false);
});

it('renders the description once and escapes it', function () {
    $html = $this->blade('<x-seo description="Shirts &amp; <b>tees</b>" />')->__toString();

    expect(substr_count($html, 'name="description"'))->toBe(1)
        ->and($html)->not->toContain('<b>tees</b>');
});

it('adds noindex only when asked', function () {
    expect((string) $this->blade('<x-seo />'))->not->toContain('noindex')
        ->and((string) $this->blade('<x-seo :noindex="true" />'))->toContain('noindex, follow');
});
