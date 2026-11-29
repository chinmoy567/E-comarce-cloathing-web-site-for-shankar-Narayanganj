<?php

use Illuminate\Support\Facades\Route;

// Spec 01, tests required #6 (11-security-hardening.md §11.4).
beforeEach(function () {
    Route::middleware('api')->post('/api/_test/echo', fn () => ['data' => 'parsed']);
});

it('rejects a body larger than 100 KB with 413 before it is handled', function () {
    $this->postJson('/api/_test/echo', ['blob' => str_repeat('a', 101 * 1024)])
        ->assertStatus(413)
        ->assertJsonPath('error.code', 'PAYLOAD_TOO_LARGE');
});

it('accepts a body under the limit', function () {
    $this->postJson('/api/_test/echo', ['blob' => str_repeat('a', 50 * 1024)])
        ->assertOk()
        ->assertJsonPath('data', 'parsed');
});

it('gives configured large-body paths their own limit', function () {
    config(['frabrilike.request.large_body_paths' => ['api/_test/echo'], 'frabrilike.request.large_body_max_kb' => 300]);

    $this->postJson('/api/_test/echo', ['blob' => str_repeat('a', 200 * 1024)])->assertOk();
    $this->postJson('/api/_test/echo', ['blob' => str_repeat('a', 301 * 1024)])->assertStatus(413);
});
