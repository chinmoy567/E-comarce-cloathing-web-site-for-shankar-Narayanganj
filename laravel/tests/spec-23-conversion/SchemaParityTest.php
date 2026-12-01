<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 23 tests required #1: every table and column of the final PostgreSQL
| schema exists in MySQL with the mapped type. Fixtures/schema.json is the
| checked-in expected list (table => column => "type [null] [stored|virtual]").
|
| It was cross-checked on 2026-11-29 against the column lists parsed from all of
| backend/migrations/*.sql: every legacy table and column is present; the only
| additions are the §4.2 generated key columns; the only legacy tables left out
| are refresh_tokens (replaced by Laravel database sessions, §5.2 step 4) and
| schema_migrations (Laravel's migrations table).
|
| A deliberate schema change updates the fixture in the same commit.
*/

uses(RefreshDatabase::class);

const FRAMEWORK_TABLES = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

/** @return array<string, array<string, string>> the live schema in the fixture's format */
function liveSchema(): array
{
    $rows = DB::select(
        'SELECT table_name AS t, column_name AS c, column_type AS ty, is_nullable AS n, extra AS e
           FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position'
    );

    $schema = [];
    foreach ($rows as $row) {
        if (in_array($row->t, FRAMEWORK_TABLES, true)) {
            continue;
        }
        $generated = str_contains($row->e, 'STORED') ? ' stored' : (str_contains($row->e, 'VIRTUAL') ? ' virtual' : '');
        // MariaDB prints integer display widths (int(11), tinyint(4)) and keeps JSON as longtext; MySQL 8 does neither.
        $type = preg_replace('/\b(tinyint|smallint|int|bigint)\((?!1\))\d+\)/', '$1', $row->ty);
        if ($type === 'longtext' && (expectedSchema()[$row->t][$row->c] ?? '') !== '' && str_starts_with(expectedSchema()[$row->t][$row->c], 'json')) {
            $type = 'json';
        }
        $schema[$row->t][$row->c] = $type.($row->n === 'YES' ? ' null' : '').$generated;
    }

    return $schema;
}

function expectedSchema(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/schema.json'), true);
}

it('has exactly the expected tables', function () {
    expect(array_keys(liveSchema()))->toEqualCanonicalizing(array_keys(expectedSchema()))
        ->and(count(expectedSchema()))->toBe(51);
});

it('has every expected column with the mapped type', function (string $table) {
    expect(liveSchema()[$table] ?? [])->toBe(expectedSchema()[$table]);
})->with(fn () => array_keys(expectedSchema()));

it('does not recreate the legacy refresh_tokens or schema_migrations tables', function () {
    expect(liveSchema())->not->toHaveKey('refresh_tokens')->not->toHaveKey('schema_migrations');
});

it('stores money as decimal and time as datetime(6), never float or timestamp', function () {
    $types = collect(expectedSchema())->flatten();

    expect($types->filter(fn ($t) => preg_match('/^(float|double|timestamp)/', $t))->all())->toBe([])
        ->and($types->filter(fn ($t) => str_starts_with($t, 'datetime') && ! str_starts_with($t, 'datetime(6)'))->all())->toBe([]);
});
