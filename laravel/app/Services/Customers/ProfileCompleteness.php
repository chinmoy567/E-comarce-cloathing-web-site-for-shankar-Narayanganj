<?php

namespace App\Services\Customers;

use App\Models\Customer;

/**
 * 02-customer §2.2/§2.3: the ONE place that decides whether a registered customer's profile is
 * complete enough to order. Checkout (spec 11) calls this on the server; no form rule mirrors it.
 * Email and postal code are optional.
 */
final class ProfileCompleteness
{
    /** @return array{complete: bool, missingFields: list<string>} */
    public static function evaluate(Customer $customer): array
    {
        $required = [
            'fullName' => [$customer->full_name],
            'phoneNumber' => [$customer->phone_number],
            'division' => [$customer->division],
            'district' => [$customer->district],
            'areaUnit' => [$customer->area_unit_type, $customer->area_unit_name],
            'wardUnit' => [$customer->ward_unit_type, $customer->ward_unit_name],
            'detailedAddress' => [$customer->detailed_address],
        ];

        $missing = [];
        foreach ($required as $name => $values) {
            foreach ($values as $value) {
                if ($value === null || trim((string) ($value instanceof \BackedEnum ? $value->value : $value)) === '') {
                    $missing[] = $name;
                    break;
                }
            }
        }

        return ['complete' => $missing === [], 'missingFields' => $missing];
    }
}
