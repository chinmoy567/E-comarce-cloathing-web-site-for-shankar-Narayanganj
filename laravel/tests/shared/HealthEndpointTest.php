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

it('never exposes versions, env values or connection details', function () {
    $body = $this->getJson('/api/health')->getContent();

    expect($body)->not->toContain((string) config('database.connections.mysql.database'))
        ->not->toContain((string) config('database.connections.mysql.host'))
        ->not->toContain(app()->version())
        ->not->toContain(PHP_VERSION);
});
