<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RawSql;

/*
| Spec 02 acceptance 2-6 and tests 1, 2, 4, 5, 8 (port of legacy
| spec-01-auth/schema.identity.test.ts). 06-rbac §5.19 requires an invalid role
| to be rejected "whether by application error or direct database access", so
| every write here is raw SQL that bypasses the models (shape S3).
*/

uses(RefreshDatabase::class);

describe('users.role CHECK (acceptance 2, test 1)', function () {
    it('rejects a direct write of role', function (string $role) {
        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => $role, 'user_identifier' => 'x']),
            RawSql::CHECK_VIOLATION,
            'users_role_(check|shape)',
        );
    })->with(['SUPER_ADMIN', 'STAFF', 'admin', '']);

    it('accepts ADMIN and MANAGER back-office rows', function () {
        RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'id-admin']);
        RawSql::insertUser(['role' => 'MANAGER', 'user_identifier' => 'id-manager']);

        expect(DB::table('users')->orderBy('role')->pluck('role')->all())->toBe(['ADMIN', 'MANAGER']);
    });
});

describe('customers phone number (acceptance 3, 4)', function () {
    it('rejects a duplicate phone number', function () {
        RawSql::insertCustomer('01712345678');

        RawSql::assertRejected(fn () => RawSql::insertCustomer('01712345678'), RawSql::DUPLICATE_KEY, 'customers_phone_number_key');
    });

    it('rejects a non-canonical phone and stores nothing', function (string $phone) {
        RawSql::assertRejected(fn () => RawSql::insertCustomer($phone), RawSql::CHECK_VIOLATION, 'customers_phone_number_format');

        expect(DB::table('customers')->count())->toBe(0);
    })->with([
        '9 digits' => '0171234567',
        '12 digits' => '017123456789',
        'operator 012' => '01212345678',
        'country-code form' => '+8801712345678',
    ]);

    it('accepts the canonical 11-digit form', function () {
        RawSql::insertCustomer('01712345678');

        expect(DB::table('customers')->where('phone_number', '01712345678')->count())->toBe(1);
    });
});

describe('customer value sets', function () {
    it('rejects an unknown value', function (string $column, string $value) {
        RawSql::assertRejected(
            fn () => RawSql::insertCustomer('01712345678', [$column => $value]),
            RawSql::CHECK_VIOLATION,
            "customers_{$column}_check",
        );
    })->with([
        'account_type' => ['account_type', 'VIP'],
        'area_unit_type' => ['area_unit_type', 'DISTRICT'],
        'ward_unit_type' => ['ward_unit_type', 'VILLAGE'],
        'lower-case account_type' => ['account_type', 'guest'],
        'lower-case area_unit_type' => ['area_unit_type', 'thana'],
        'lower-case ward_unit_type' => ['ward_unit_type', 'ward'],
    ]);

    it('defaults account_type to GUEST', function () {
        $id = RawSql::insertCustomer('01712345678');

        expect(DB::table('customers')->where('id', $id)->value('account_type'))->toBe('GUEST');
    });
});

describe('one account per mobile number (test 2)', function () {
    it('rejects a second login on the same phone number, even for another customer row', function () {
        $a = RawSql::insertCustomer('01712345678');
        $b = RawSql::insertCustomer('01812345678');
        RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01712345678', 'customer_id' => $a]);

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01712345678', 'customer_id' => $b]),
            RawSql::DUPLICATE_KEY,
            'users_phone_number_key',
        );
    });

    it('rejects a duplicate user_identifier', function () {
        RawSql::insertUser(['role' => 'MANAGER', 'user_identifier' => 'mgr01']);

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'MANAGER', 'user_identifier' => 'mgr01']),
            RawSql::DUPLICATE_KEY,
            'users_user_identifier_key',
        );
    });
});

describe('customer / back-office separation (acceptance 6, test 4)', function () {
    it('rejects a CUSTOMER row without a customer_id', function () {
        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01712345678']),
            RawSql::CHECK_VIOLATION,
            'users_role_shape',
        );
    });

    it('rejects a CUSTOMER row without a phone number', function () {
        $customer = RawSql::insertCustomer('01712345678');

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'CUSTOMER', 'customer_id' => $customer]),
            RawSql::CHECK_VIOLATION,
            'users_role_shape',
        );
    });

    it('rejects a back-office row carrying a customer_id', function (string $role) {
        $customer = RawSql::insertCustomer('01712345678');

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => $role, 'user_identifier' => 'staff1', 'customer_id' => $customer]),
            RawSql::CHECK_VIOLATION,
            'users_role_shape',
        );
    })->with(['ADMIN', 'MANAGER']);

    it('rejects a MANAGER row without a user_identifier', function () {
        RawSql::assertRejected(fn () => RawSql::insertUser(['role' => 'MANAGER']), RawSql::CHECK_VIOLATION, 'users_role_shape');
    });

    it('rejects a second login identity for one customer record (§2.9.8)', function () {
        $customer = RawSql::insertCustomer('01712345678');
        RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01712345678', 'customer_id' => $customer]);

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01812345678', 'customer_id' => $customer]),
            RawSql::DUPLICATE_KEY,
            'users_customer_id_key',
        );
    });

    it('refuses to delete a customer row that has a login (ON DELETE RESTRICT)', function () {
        $customer = RawSql::insertCustomer('01712345678');
        RawSql::insertUser(['role' => 'CUSTOMER', 'phone_number' => '01712345678', 'customer_id' => $customer]);

        RawSql::assertRejected(
            fn () => DB::table('customers')->where('id', $customer)->delete(),
            RawSql::FK_ROW_REFERENCED,
            'users_customer_id_fkey',
        );
    });
});

describe('single system admin (acceptance 5, test 5)', function () {
    it('rejects a second is_system_admin row', function () {
        RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'admin1', 'is_system_admin' => 1]);

        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'admin2', 'is_system_admin' => 1]),
            RawSql::DUPLICATE_KEY,
            'users_single_system_admin_key',
        );
    });

    it('allows any number of ordinary Admin rows next to the system Admin', function () {
        RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'admin1', 'is_system_admin' => 1]);
        RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'admin2']);
        RawSql::insertUser(['role' => 'ADMIN', 'user_identifier' => 'admin3']);

        expect(DB::table('users')->whereNotNull('system_admin_flag')->count())->toBe(1)
            ->and(DB::table('users')->count())->toBe(3);
    });

    it('rejects a system designation on a non-Admin role', function () {
        RawSql::assertRejected(
            fn () => RawSql::insertUser(['role' => 'MANAGER', 'user_identifier' => 'mgr1', 'is_system_admin' => 1]),
            RawSql::CHECK_VIOLATION,
            'users_system_admin_is_admin',
        );
    });
});

describe('address discriminators (test 8)', function () {
    it('stores THANA/WARD as written rather than coercing them', function () {
        $id = RawSql::insertCustomer('01712345678');

        expect((array) DB::table('customers')->where('id', $id)->first(['area_unit_type', 'ward_unit_type']))
            ->toBe(['area_unit_type' => 'THANA', 'ward_unit_type' => 'WARD']);
    });

    it('stores the UPAZILA/UNION convention just as faithfully', function () {
        $id = RawSql::insertCustomer('01912345678', ['area_unit_type' => 'UPAZILA', 'ward_unit_type' => 'UNION']);

        expect((array) DB::table('customers')->where('id', $id)->first(['area_unit_type', 'ward_unit_type']))
            ->toBe(['area_unit_type' => 'UPAZILA', 'ward_unit_type' => 'UNION']);
    });
});

describe('audit_logs actor', function () {
    it('rejects an actor_type outside USER/SYSTEM', function () {
        RawSql::assertRejected(
            fn () => DB::table('audit_logs')->insert([
                'id' => (string) Str::uuid(),
                'entity_type' => 'order',
                'action' => 'status_change',
                'actor_type' => 'ROBOT',
            ]),
            RawSql::CHECK_VIOLATION,
            'audit_logs_actor_type_check',
        );
    });
});
