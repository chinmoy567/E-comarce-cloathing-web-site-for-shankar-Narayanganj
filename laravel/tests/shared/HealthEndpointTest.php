<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Spec 01, tests required #1.
it('returns 200 with the documented health shape', function () {
    $response = $this->getJson('/api/health');

    $response->assertOk()
        ->assertExactJson(['data' => [
            'status' => 'ok',
            'uptimeSeconds' => $response->json('data.uptimeSeconds'),
            'database' => 'ok',
        ]]);

    expect($response->json('data.uptimeSeconds'))->toBeInt()->toBeGreaterThanOrEqual(0);
});

// Ported from backend/tests/shared/app.test.ts "echoes an X-Request-Id header".
it('sends a fresh server-generated X-Request-Id on a successful response', function () {
    $response = $this->getJson('/api/health', ['X-Request-Id' => 'client-chosen-id']);

    $id = $response->headers->get('X-Request-Id');
    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->not->toBe('client-chosen-id')
        ->and($this->getJson('/api/health')->headers->get('X-Request-Id'))->not->toBe($id);
});

it('never exposes versions, env values or connection details', function () {
    $body = $this->getJson('/api/health')->getContent();

    expect($body)->not->toContain((string) config('database.connections.mysql.database'))
        ->not->toContain((string) config('database.connections.mysql.host'))
        ->not->toContain(app()->version())
        ->not->toContain(PHP_VERSION);
});
