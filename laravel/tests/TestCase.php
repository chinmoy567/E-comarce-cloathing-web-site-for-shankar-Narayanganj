<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Guard: RefreshDatabase / migrate:fresh must never touch a real database.
        $database = (string) config('database.connections.mysql.database');
        if (config('database.default') !== 'mysql' || ! str_ends_with($database, '_test')) {
            throw new RuntimeException('Tests must run against a MySQL database whose name ends in _test.');
        }

        // No test may reach a real external provider.
        Http::preventStrayRequests();

        // Views render without a compiled Vite manifest.
        $this->withoutVite();
    }
}
