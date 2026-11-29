<?php

namespace App\Support;

use App\Enums\AreaUnitType;
use App\Enums\WardUnitType;

/**
 * The shared Bangladesh address (02-customer.md §2.2), used the same way for
 * registered customers and guest references. Upazila/Thana and Union/Ward are
 * one field each with a type discriminator, not two fields each.
 */
final readonly class CustomerAddress
{
    public function __construct(
        public string $division,
        public string $district,
        public AreaUnitType $areaUnitType,
        public string $areaUnitName,
        public WardUnitType $wardUnitType,
        public string $wardUnitName,
        public string $detailedAddress,
        public ?string $postalCode = null,
    ) {}

    /** @return array<string, string|null> the customers table columns */
    public function toColumns(): array
    {
        return [
            'division' => $this->division,
            'district' => $this->district,
            'area_unit_type' => $this->areaUnitType->value,
            'area_unit_name' => $this->areaUnitName,
            'ward_unit_type' => $this->wardUnitType->value,
            'ward_unit_name' => $this->wardUnitName,
            'detailed_address' => $this->detailedAddress,
            'postal_code' => $this->postalCode,
        ];
    }
}
