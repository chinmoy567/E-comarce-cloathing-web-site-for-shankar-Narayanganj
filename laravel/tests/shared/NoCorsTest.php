<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Spec 01, tests required #5 (11-security-hardening.md §11.5).
it('sends no CORS allow headers to a foreign origin', function () {
    $this->getJson('/api/health', ['Origin' => 'https://evil.example'])
        ->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
});

it('does not answer a cross-origin preflight with an allowance', function () {
    $this->call('OPTIONS', '/api/health', [], [], [], [
        'HTTP_ORIGIN' => 'https://evil.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])->assertHeaderMissing('Access-Control-Allow-Origin');
});
