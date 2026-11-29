<?php

use App\Enums\AccountType;
use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Exceptions\Conflict;
use App\Exceptions\ValidationFailed;
use App\Models\Customer;
use App\Services\Customers\CustomerService;
use App\Support\CustomerAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 02 CustomerService (port of legacy shared/customers.repository.test.ts,
| except the concurrency case, which is in CustomerConcurrencyTest). Real MySQL:
| the guarantee is the phone unique key plus a real upsert (shape S1).
*/

uses(RefreshDatabase::class);

function urbanAddress(string $detailed = 'House 1, Road 2'): CustomerAddress
{
    return new CustomerAddress('Dhaka', 'Dhaka', AreaUnitType::THANA, 'Gulshan', WardUnitType::WARD, 'Ward 19', $detailed, '1212');
}

beforeEach(function () {
    $this->customers = app(CustomerService::class);
});

describe('upsertByPhone', function () {
    it('reuses the row whichever phone format the caller passes', function () {
        $a = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress());
        $b = $this->customers->upsertByPhone('Test Customer', '+8801712345678', null, urbanAddress());
        $c = $this->customers->upsertByPhone('Test Customer', '8801712345678', null, urbanAddress());

        expect($b->id)->toBe($a->id)
            ->and($c->id)->toBe($a->id)
            ->and($a->phone_number)->toBe('01712345678')
            ->and(Customer::count())->toBe(1);
    });

    it('creates a GUEST row by default', function () {
        $customer = $this->customers->upsertByPhone('Test Customer', '01712345678', 'a@example.com', urbanAddress());

        expect($customer->account_type)->toBe(AccountType::GUEST)
            ->and($customer->email)->toBe('a@example.com');
    });

    it('refreshes the stored name and address on reuse', function () {
        $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress());

        $updated = $this->customers->upsertByPhone('New Name', '01712345678', null, urbanAddress('House 9, Road 4'));

        expect($updated->full_name)->toBe('New Name')
            ->and($updated->detailed_address)->toBe('House 9, Road 4');
    });

    it('keeps the stored email when the new call has none', function () {
        $this->customers->upsertByPhone('Test Customer', '01712345678', 'keep@example.com', urbanAddress());

        $again = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress());

        expect($again->email)->toBe('keep@example.com');
    });

    it('never downgrades a REGISTERED record to GUEST', function () {
        $created = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress(), AccountType::REGISTERED);

        $afterGuestCheckout = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress(), AccountType::GUEST);

        expect($afterGuestCheckout->account_type)->toBe(AccountType::REGISTERED)
            ->and($afterGuestCheckout->id)->toBe($created->id);
    });

    it('rejects an invalid phone before touching the database', function () {
        expect(fn () => $this->customers->upsertByPhone('X', '0171234567', null, urbanAddress()))
            ->toThrow(ValidationFailed::class)
            ->and(Customer::count())->toBe(0);
    });
});

describe('lookups', function () {
    it('finds a record by any accepted phone format', function () {
        $created = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress());

        expect($this->customers->findByPhone('+8801712345678')?->id)->toBe($created->id)
            ->and($this->customers->findById($created->id)?->id)->toBe($created->id);
    });

    it('returns null for an unknown number or id', function () {
        expect($this->customers->findByPhone('01999999999'))->toBeNull()
            ->and($this->customers->findById('00000000-0000-4000-8000-000000000000'))->toBeNull();
    });
});

describe('createGuestReference', function () {
    it('conflicts with CUSTOMER_PHONE_EXISTS on a known number', function () {
        $this->customers->createGuestReference('Test Customer', '01712345678', null, urbanAddress());

        try {
            $this->customers->createGuestReference('Other', '+8801712345678', null, urbanAddress());
            $this->fail('expected a conflict');
        } catch (Conflict $e) {
            expect($e->clientCode())->toBe('CUSTOMER_PHONE_EXISTS')
                ->and($e->status())->toBe(409);
        }
        expect(Customer::count())->toBe(1);
    });

    it('creates a GUEST reference with a normalized phone', function () {
        $customer = $this->customers->createGuestReference('Test Customer', '+880 1712-345678', null, urbanAddress());

        expect($customer->account_type)->toBe(AccountType::GUEST)
            ->and($customer->phone_number)->toBe('01712345678');
    });
});

describe('address round-trip (test 8)', function () {
    it('preserves both naming conventions exactly as stored', function () {
        $urban = $this->customers->upsertByPhone('Urban', '01712345678', null, urbanAddress());
        $rural = $this->customers->upsertByPhone('Rural Customer', '01912345678', null, new CustomerAddress(
            'Khulna', 'Jessore', AreaUnitType::UPAZILA, 'Abhaynagar', WardUnitType::UNION, 'Prembag', 'Village road', null,
        ));

        expect($urban->fresh()->address())->toEqual(urbanAddress())
            ->and($rural->fresh()->area_unit_type)->toBe(AreaUnitType::UPAZILA)
            ->and($rural->fresh()->ward_unit_type)->toBe(WardUnitType::UNION)
            ->and($rural->fresh()->postal_code)->toBeNull();
    });
});

describe('promoteToRegistered (§2.9.8)', function () {
    it('flips the account type in place, keeping the same row', function () {
        $guest = $this->customers->upsertByPhone('Test Customer', '01712345678', null, urbanAddress());

        $promoted = $this->customers->promoteToRegistered($guest->id);

        expect($promoted->id)->toBe($guest->id)
            ->and($promoted->account_type)->toBe(AccountType::REGISTERED)
            ->and(Customer::count())->toBe(1);
    });

    it('returns null for an unknown id', function () {
        expect($this->customers->promoteToRegistered('00000000-0000-4000-8000-000000000000'))->toBeNull();
    });
});

describe('updateAddress', function () {
    it('replaces the address and leaves identity fields alone', function () {
        $customer = $this->customers->upsertByPhone('Test Customer', '01712345678', 'a@example.com', urbanAddress());
        $rural = new CustomerAddress('Khulna', 'Jessore', AreaUnitType::UPAZILA, 'Abhaynagar', WardUnitType::UNION, 'Prembag', 'Village road');

        $updated = $this->customers->updateAddress($customer->id, $rural);

        expect($updated->address())->toEqual($rural)
            ->and($updated->full_name)->toBe('Test Customer')
            ->and($updated->phone_number)->toBe('01712345678')
            ->and($updated->email)->toBe('a@example.com');
    });
});

describe('list', function () {
    it('pages newest first with the full total and no repeats', function () {
        foreach (['01711111111', '01722222222', '01733333333'] as $phone) {
            $this->customers->upsertByPhone('C '.$phone, $phone, null, urbanAddress());
        }

        $first = $this->customers->list(perPage: 2, page: 1);
        $second = $this->customers->list(perPage: 2, page: 2);

        $ids = collect($first->items())->merge($second->items())->pluck('id');
        expect($first->total())->toBe(3)
            ->and($first->items())->toHaveCount(2)
            ->and($second->items())->toHaveCount(1)
            ->and($ids->unique())->toHaveCount(3);
    });
});
