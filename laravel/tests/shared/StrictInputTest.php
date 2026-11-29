<?php

use Illuminate\Support\Facades\Route;
use Tests\shared\Fixtures\StrictRequest;

// Spec 01, tests required #3 (11-security-hardening.md §11.6).
beforeEach(function () {
    Route::middleware('api')->post('/api/_test/strict', fn (StrictRequest $request) => ['data' => $request->validated()]);
});

it('rejects an unknown field with 400 VALIDATION_ERROR naming the field', function () {
    $response = $this->postJson('/api/_test/strict', ['a' => 'x', 'b' => 1]);

    $response->assertStatus(400)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.details.0.field', 'b');
    expect($response->json('requestId'))->toBe($response->headers->get('X-Request-Id'));
});

it('accepts input that only uses declared fields, including wildcards', function () {
    $this->postJson('/api/_test/strict', ['a' => 'x', 'items' => [['id' => 1], ['id' => 2]], 'meta' => ['free' => 'form']])
        ->assertOk()
        ->assertJsonPath('data.a', 'x');
});

it('rejects an unknown nested field under a wildcard rule', function () {
    $this->postJson('/api/_test/strict', ['a' => 'x', 'items' => [['id' => 1, 'price' => 1]]])
        ->assertStatus(400)
        ->assertJsonPath('error.details.0.field', 'items.0.price');
});

it('reports normal rule failures in the same envelope', function () {
    $this->postJson('/api/_test/strict', [])
        ->assertStatus(400)
        ->assertJsonPath('error.code', 'VALIDATION_ERROR')
        ->assertJsonPath('error.details.0.field', 'a');
});
