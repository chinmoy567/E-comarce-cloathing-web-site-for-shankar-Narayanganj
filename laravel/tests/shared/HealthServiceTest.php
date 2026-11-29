<?php

use App\Services\HealthService;
use Illuminate\Support\Facades\DB;

// Ported from backend/tests/shared/health.repository.test.ts: a broken database must
// surface as "unavailable", never as an empty success. No RefreshDatabase: this test
// swaps the connection to an unreachable port.

it('reports the database as ok when it is reachable', function () {
    expect(app(HealthService::class)->check()['database'])->toBe('ok');
});

it('reports the database as unavailable, without throwing, when it is unreachable', function () {
    $original = config('database.connections.mysql.port');
    config(['database.connections.mysql.port' => 1]);
    DB::purge('mysql');

    try {
        $result = app(HealthService::class)->check();
    } finally {
        config(['database.connections.mysql.port' => $original]);
        DB::purge('mysql');
    }

    expect($result)->toBe(['status' => 'ok', 'uptimeSeconds' => 0, 'database' => 'unavailable']);
});

it('returns the unavailable result over HTTP with status 200', function () {
    $original = config('database.connections.mysql.port');
    config(['database.connections.mysql.port' => 1, 'session.driver' => 'array']);
    DB::purge('mysql');

    try {
        $response = $this->getJson('/api/health');
    } finally {
        config(['database.connections.mysql.port' => $original]);
        DB::purge('mysql');
    }

    $response->assertOk()->assertJsonPath('data.database', 'unavailable');
});
