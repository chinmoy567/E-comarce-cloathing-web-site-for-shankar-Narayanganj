<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Spec 02 acceptance 12 and test 10 (port of legacy shared/transaction.test.ts).
| Every later atomic rule (order creation, stock, coupon usage, the shipment /
| order cascade) relies on DB::transaction() on InnoDB, so it is proved once
| here. No RefreshDatabase: that would turn these transactions into savepoints
| inside its own, and the claim is about real commits and rollbacks.
*/

const TX_PHONES = ['01711111111', '01722222222', '01733333333', '01744444444'];

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);
    DB::table('customers')->whereIn('phone_number', TX_PHONES)->delete();
});

afterEach(function () {
    DB::table('customers')->whereIn('phone_number', TX_PHONES)->delete();
});

function txCount(): int
{
    return DB::table('customers')->whereIn('phone_number', TX_PHONES)->count();
}

it('runs every identity table on InnoDB', function () {
    $rows = DB::select(
        "SELECT table_name AS name, engine AS engine_name FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('customers', 'users', 'permissions', 'user_permissions', 'audit_logs')"
    );

    expect($rows)->toHaveCount(5)
        ->and(collect($rows)->pluck('engine_name')->unique()->values()->all())->toBe(['InnoDB']);
});

it('commits when the callback returns, and hands back its result', function () {
    $result = DB::transaction(function () {
        RawSql::insertCustomer('01711111111');

        return 'result';
    });

    expect($result)->toBe('result')->and(txCount())->toBe(1);
});

it('rolls back every statement when the callback throws (acceptance 12)', function () {
    $sentinel = new RuntimeException('deliberate failure');

    try {
        DB::transaction(function () use ($sentinel) {
            RawSql::insertCustomer('01722222222');
            throw $sentinel;
        });
    } catch (RuntimeException $e) {
        // The caller's own exception, not a rollback error.
        expect($e)->toBe($sentinel);
    }

    expect(txCount())->toBe(0)->and(DB::transactionLevel())->toBe(0);
});

it('rolls back all statements, not only the one that failed', function () {
    expect(fn () => DB::transaction(function () {
        RawSql::insertCustomer('01733333333');
        RawSql::insertCustomer('01744444444');
        RawSql::insertCustomer('01733333333'); // duplicate: the database rejects it
    }))->toThrow(QueryException::class, 'customers_phone_number_key');

    expect(txCount())->toBe(0);
});

it('leaves the connection usable after repeated failures', function () {
    for ($i = 0; $i < 15; $i++) {
        try {
            DB::transaction(fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }
    }

    expect(DB::transactionLevel())->toBe(0)
        ->and(DB::transaction(fn () => RawSql::insertCustomer('01711111111')))->toBeString()
        ->and(txCount())->toBe(1);
});
