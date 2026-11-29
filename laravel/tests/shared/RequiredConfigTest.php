<?php

use App\Support\RequiredConfig;

// Spec 01, tests required #2.
it('throws at startup naming a missing required key', function (string $envKey, string $path) {
    config([$path => null]);

    expect(fn () => RequiredConfig::check())->toThrow(RuntimeException::class, $envKey);
})->with([
    ['APP_KEY', 'app.key'],
    ['DB_DATABASE', 'database.connections.mysql.database'],
    ['APP_URL', 'app.url'],
]);

it('never prints any configured value in the error', function () {
    $appKey = (string) config('app.key');
    $password = 'not-a-real-password-123';
    config(['database.connections.mysql.database' => '', 'database.connections.mysql.password' => $password]);

    try {
        RequiredConfig::check();
        $this->fail('Expected an exception');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('DB_DATABASE')
            ->not->toContain($appKey)
            ->not->toContain($password);
    }
});

it('passes when every required key is set', function () {
    RequiredConfig::check();
    expect(true)->toBeTrue();
});

it('skips the check only for console commands that must run before .env is complete', function () {
    expect(RequiredConfig::shouldSkip(true, ['artisan', 'key:generate']))->toBeTrue()
        ->and(RequiredConfig::shouldSkip(true, ['artisan', 'package:discover']))->toBeTrue()
        ->and(RequiredConfig::shouldSkip(true, ['artisan', 'migrate']))->toBeFalse()
        ->and(RequiredConfig::shouldSkip(false, ['artisan', 'key:generate']))->toBeFalse();
});
