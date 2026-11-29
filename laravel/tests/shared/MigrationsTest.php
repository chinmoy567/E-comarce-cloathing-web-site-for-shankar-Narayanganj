<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 01, tests required #8. No RefreshDatabase: migrate:fresh issues DDL.

it('creates the framework and identity tables with migrate:fresh on MySQL', function () {
    expect(Artisan::call('migrate:fresh', ['--force' => true]))->toBe(0);

    $tables = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs',
        // Spec 02 identity tables.
        'customers', 'users', 'permissions', 'user_permissions', 'audit_logs'];
    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }
});

it('applies each migration once when migrate runs twice', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $count = DB::table('migrations')->count();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Nothing to migrate')
        ->and(DB::table('migrations')->count())->toBe($count);
});

it('uses InnoDB, utf8mb4_unicode_ci and a UTC session time zone', function () {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $tables = DB::select(
        'SELECT table_name AS name, engine AS engine_name, table_collation AS collation_name FROM information_schema.tables WHERE table_schema = DATABASE()'
    );
    foreach ($tables as $table) {
        expect($table->engine_name)->toBe('InnoDB')
            ->and($table->collation_name)->toBe('utf8mb4_unicode_ci');
    }

    expect(DB::selectOne('SELECT @@session.time_zone AS tz')->tz)->toBe('+00:00');
});
