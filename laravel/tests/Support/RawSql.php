<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Raw-SQL helpers for constraint tests (test skill shape S3). They bypass the
 * models on purpose: the claim under test is that the database refuses the row.
 */
final class RawSql
{
    public const DUPLICATE_KEY = 1062;

    public const CHECK_VIOLATION = 3819;

    public const FK_PARENT_MISSING = 1452;

    public const FK_ROW_REFERENCED = 1451;

    /** Runs $write and asserts MySQL rejects it with $errorCode, naming a constraint that matches $constraint (regex). */
    public static function assertRejected(Closure $write, int $errorCode, string $constraint): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (QueryException $e) {
            // MariaDB reports a CHECK violation as 4025 where MySQL says 3819.
            $accepted = $errorCode === self::CHECK_VIOLATION ? [self::CHECK_VIOLATION, 4025] : [$errorCode];
            Assert::assertContains($e->errorInfo[1] ?? null, $accepted, 'Unexpected MySQL error: '.$e->getMessage());
            Assert::assertMatchesRegularExpression('/'.$constraint.'/', $e->getMessage());

            return;
        }

        Assert::fail("The database accepted a write that {$constraint} should reject.");
    }

    /** Inserts a customer row directly and returns its id. */
    public static function insertCustomer(string $phone, array $overrides = []): string
    {
        $id = (string) Str::uuid();
        DB::table('customers')->insert(array_merge([
            'id' => $id,
            'full_name' => 'Raw Customer',
            'phone_number' => $phone,
            'division' => 'Dhaka',
            'district' => 'Dhaka',
            'area_unit_type' => 'THANA',
            'area_unit_name' => 'Gulshan',
            'ward_unit_type' => 'WARD',
            'ward_unit_name' => 'Ward 19',
            'detailed_address' => 'House 1',
        ], $overrides));

        return $id;
    }

    /** Inserts one row into any table directly (adding a UUID id unless $columns has one or $withId is false) and returns the id. */
    public static function insertRow(string $table, array $columns, bool $withId = true): ?string
    {
        if ($withId) {
            $columns['id'] ??= (string) Str::uuid();
        }
        DB::table($table)->insert($columns);

        return $columns['id'] ?? null;
    }

    /** Inserts a users row directly and returns its id. */
    public static function insertUser(array $columns): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(array_merge(['id' => $id, 'password_hash' => 'h'], $columns));

        return $id;
    }
}
