<?php

namespace App\Services\Orders;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;
use App\Exceptions\Unprocessable;
use App\Models\GeoDistrict;
use App\Models\GeoDivision;
use App\Support\CustomerAddress;
use App\Support\Phone;

/**
 * 02-customer 2.9.3: the guest fields are checked in this exact order and the first failure is returned, so
 * a request that is wrong at several steps always reports the earliest one:
 *   1 required-field presence, 2 Bangladesh phone format, 3 address structure, 4 email format (only if given).
 * (Cart content and payment-method checks are steps 5 and 6, done by the order service.)
 */
final class GuestCheckoutValidator
{
    /** @var array<string, string> field => message when missing */
    private const REQUIRED = [
        'full_name' => 'Full name is required.',
        'phone_number' => 'Phone number is required.',
        'division' => 'Division is required.',
        'district' => 'District is required.',
        'area_unit_type' => 'Choose Upazila or Thana.',
        'area_unit_name' => 'Upazila or Thana name is required.',
        'ward_unit_type' => 'Choose Union or Ward.',
        'ward_unit_name' => 'Union or Ward name is required.',
        'detailed_address' => 'Detailed address is required.',
    ];

    /**
     * @param  array<string, mixed>  $input
     * @return array{full_name: string, phone_number: string, email: ?string, address: CustomerAddress}
     *
     * @throws Unprocessable GUEST_FIELDS_INVALID naming the first failing field
     */
    public function validate(array $input): array
    {
        // Step 1: presence.
        foreach (self::REQUIRED as $field => $message) {
            if (trim((string) ($input[$field] ?? '')) === '') {
                throw $this->fail($field, $message);
            }
        }

        // Step 2: phone format.
        if (! Phone::isValid((string) $input['phone_number'])) {
            throw $this->fail('phone_number', 'Enter a valid Bangladesh mobile number, for example 01712345678.');
        }

        // Step 3: address structure: the two discriminators and the division/district pair.
        $areaType = AreaUnitType::tryFrom((string) $input['area_unit_type']);
        if ($areaType === null) {
            throw $this->fail('area_unit_type', 'Choose Upazila or Thana.');
        }
        $wardType = WardUnitType::tryFrom((string) $input['ward_unit_type']);
        if ($wardType === null) {
            throw $this->fail('ward_unit_type', 'Choose Union or Ward.');
        }
        $division = GeoDivision::query()->where('name', trim((string) $input['division']))->first();
        if ($division === null) {
            throw $this->fail('division', 'Choose a division from the list.');
        }
        if (! GeoDistrict::query()->where('division_id', $division->id)->where('name', trim((string) $input['district']))->exists()) {
            throw $this->fail('district', 'Choose a district that belongs to the division.');
        }

        // Step 4: email, only when supplied.
        $email = trim((string) ($input['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw $this->fail('email', 'Enter a valid email address.');
        }

        return [
            'full_name' => trim((string) $input['full_name']),
            'phone_number' => Phone::normalize((string) $input['phone_number']),
            'email' => $email === '' ? null : mb_strtolower($email),
            'address' => new CustomerAddress(
                trim((string) $input['division']),
                trim((string) $input['district']),
                $areaType,
                trim((string) $input['area_unit_name']),
                $wardType,
                trim((string) $input['ward_unit_name']),
                trim((string) $input['detailed_address']),
                ($postal = trim((string) ($input['postal_code'] ?? ''))) === '' ? null : $postal,
            ),
        ];
    }

    private function fail(string $field, string $message): Unprocessable
    {
        return Unprocessable::withCode('GUEST_FIELDS_INVALID', $message, [['field' => 'guest.'.$field, 'message' => $message]]);
    }
}
