<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Step 24: on a phone every footer link and the logo link must be at least 44px tall; the desktop layout is unchanged,
// so the sizing classes are max-md only.
it('gives the logo and the footer links a 44px tap height on phones only', function () {
    $html = $this->get('/')->assertOk()->getContent();

    preg_match_all('#<a [^>]*class="[^"]*"[^>]*>(Frabrilike|All products|Track Order)</a>#', $html, $m, PREG_SET_ORDER);
    $footer = collect($m)->filter(fn ($x) => str_contains($x[0], 'max-md:min-h-[44px]'))->pluck(1);

    expect($footer->all())->toContain('Frabrilike')->and($footer->filter(fn ($t) => $t === 'Track Order')->count())->toBeGreaterThanOrEqual(1)
        ->and($footer->all())->toContain('All products');
});
