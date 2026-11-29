<?php

use App\Exceptions\Conflict;
use App\Exceptions\Upstream;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

// Spec 01, tests required #4 and acceptance criteria 7-8.
beforeEach(function () {
    $this->logPath = storage_path('logs/test-exception-hygiene.log');
    File::delete($this->logPath);
    config([
        'logging.default' => 'hygiene',
        'logging.channels.hygiene' => ['driver' => 'single', 'path' => $this->logPath, 'level' => 'debug'],
    ]);

    Route::middleware('api')->get('/api/_test/boom', fn () => throw new RuntimeException('boom secret-detail'));
    Route::middleware('api')->get('/api/_test/conflict', fn () => throw new Conflict('This order was already confirmed.'));
    Route::middleware('api')->get('/api/_test/specific', fn () => throw Conflict::withCode('CUSTOMER_PHONE_EXISTS', 'This phone number is already in use.'));
    Route::middleware('api')->get('/api/_test/upstream', fn () => throw new Upstream('Pathao said: token xyz expired'));
});

afterEach(fn () => File::delete($this->logPath));

it('returns the generic message for an unexpected exception and logs the original with the request id', function () {
    $response = $this->getJson('/api/_test/boom');

    $response->assertStatus(500)
        ->assertExactJson([
            'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'An unexpected error occurred.'],
            'requestId' => $response->headers->get('X-Request-Id'),
        ]);
    expect($response->getContent())->not->toContain('boom')->not->toContain('secret-detail');

    $log = File::get($this->logPath);
    expect($log)->toContain('boom secret-detail')
        ->toContain($response->headers->get('X-Request-Id'));
});

it('passes a business exception message through with its code', function () {
    $this->getJson('/api/_test/conflict')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CONFLICT')
        ->assertJsonPath('error.message', 'This order was already confirmed.');
});

it('passes a specific error code through with the class status (spec 02 error table)', function () {
    $this->getJson('/api/_test/specific')
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'CUSTOMER_PHONE_EXISTS')
        ->assertJsonPath('error.message', 'This phone number is already in use.');
});

it('never shows the message of a 5xx business exception', function () {
    $response = $this->getJson('/api/_test/upstream');

    $response->assertStatus(502)->assertJsonPath('error.code', 'UPSTREAM_ERROR')
        ->assertJsonPath('error.message', 'An unexpected error occurred.');
    expect($response->getContent())->not->toContain('xyz');
});

it('returns NOT_FOUND in the envelope for an unknown api route', function () {
    $response = $this->getJson('/api/does-not-exist');

    $response->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    expect($response->json('requestId'))->toBe($response->headers->get('X-Request-Id'));
});
