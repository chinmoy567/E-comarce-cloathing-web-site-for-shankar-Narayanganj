<?php

namespace App\Services\Customers;

use App\Enums\AccountType;
use App\Exceptions\Conflict;
use App\Models\Customer;
use App\Support\CustomerAddress;
use App\Support\Phone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of the customers table (spec 02). Registered customers and
 * guest references share one row per phone number (02-customer.md §2.9.4), and
 * every phone passes through Phone::normalize() before storage or lookup.
 */
final class CustomerService
{
    public function findByPhone(string $phone): ?Customer
    {
        return Customer::query()->where('phone_number', Phone::normalize($phone))->first();
    }

    public function findById(string $id): ?Customer
    {
        return Customer::query()->find($id);
    }

    /**
     * Creates a new guest reference. Fails if the phone is already known; callers
     * that want "create or reuse" use upsertByPhone().
     *
     * @throws Conflict CUSTOMER_PHONE_EXISTS
     */
    public function createGuestReference(string $fullName, string $phone, ?string $email, CustomerAddress $address): Customer
    {
        $customer = new Customer([
            'full_name' => $fullName,
            'phone_number' => Phone::normalize($phone),
            'email' => $email,
            ...$address->toColumns(),
        ]);
        $customer->account_type = AccountType::GUEST;

        try {
            $customer->save();
        } catch (UniqueConstraintViolationException $e) {
            throw $this->phoneConflict($e);
        }

        return $customer->refresh();
    }

    /**
     * Creates the customer row for this phone, or refreshes the existing one, in a
     * single INSERT ... ON DUPLICATE KEY UPDATE, so concurrent guest checkouts from
     * one number can never create two rows (spec 02 acceptance 10).
     *
     * On reuse: name and address are replaced, a null email keeps the stored one,
     * and a REGISTERED record is never downgraded to GUEST.
     */
    public function upsertByPhone(
        string $fullName,
        string $phone,
        ?string $email,
        CustomerAddress $address,
        AccountType $accountType = AccountType::GUEST,
    ): Customer {
        $phone = Phone::normalize($phone);
        $columns = [
            'full_name' => $fullName,
            'email' => $email,
            ...$address->toColumns(),
        ];

        // Values are bound again in the UPDATE part instead of using VALUES(),
        // which MySQL 8 deprecates and MariaDB's alias form does not support.
        $set = [
            "account_type = IF(account_type = 'REGISTERED', 'REGISTERED', ?)",
            'full_name = ?',
            'email = COALESCE(?, email)',
            'division = ?', 'district = ?', 'area_unit_type = ?', 'area_unit_name = ?',
            'ward_unit_type = ?', 'ward_unit_name = ?', 'detailed_address = ?', 'postal_code = ?',
        ];

        DB::insert(
            'INSERT INTO customers (id, account_type, phone_number, '.implode(', ', array_keys($columns)).')
             VALUES ('.implode(', ', array_fill(0, count($columns) + 3, '?')).')
             ON DUPLICATE KEY UPDATE '.implode(', ', $set),
            [
                (string) Str::orderedUuid(), $accountType->value, $phone, ...array_values($columns),
                $accountType->value, ...array_values($columns),
            ],
        );

        return Customer::query()->where('phone_number', $phone)->firstOrFail();
    }

    /** Guest -> registered in place, keeping the same row (02-customer.md §2.9.8). */
    public function promoteToRegistered(string $id): ?Customer
    {
        $customer = $this->findById($id);
        if ($customer === null) {
            return null;
        }

        $customer->account_type = AccountType::REGISTERED;
        $customer->save();

        return $customer->refresh();
    }

    public function updateAddress(string $id, CustomerAddress $address): ?Customer
    {
        $customer = $this->findById($id);
        if ($customer === null) {
            return null;
        }

        $customer->fill($address->toColumns())->save();

        return $customer->refresh();
    }

    /**
     * A back-office correction of contact and address columns (spec 13, 05-admin-operations 5.7). The caller passes
     * only whitelisted columns: account_type and phone_number are never among them.
     *
     * @param  array<string, mixed>  $columns
     */
    public function adminCorrect(string $id, array $columns): ?Customer
    {
        $customer = $this->findById($id);
        if ($customer === null) {
            return null;
        }

        $customer->fill(array_intersect_key($columns, array_flip($customer->getFillable())))->save();

        return $customer->refresh();
    }

    /** Newest first. Page and size come from a ListRequest (1-100, default 20). */
    public function list(int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        return Customer::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    private function phoneConflict(UniqueConstraintViolationException $e): Conflict|UniqueConstraintViolationException
    {
        return str_contains($e->getMessage(), 'customers_phone_number_key')
            ? Conflict::withCode('CUSTOMER_PHONE_EXISTS', 'A customer with this phone number already exists.')
            : $e;
    }
}
