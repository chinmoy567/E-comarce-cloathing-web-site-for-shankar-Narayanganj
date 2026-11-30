<?php

namespace App\Services\Courier\Data;

/**
 * What every adapter receives (04-courier §4.9, spec 14): provider-neutral, built once from the order. The amounts are
 * the server-computed, discounted total (§4.2, §8.16b); codAmount is '0.00' for a prepaid bKash order (§4.4).
 */
final readonly class CourierShipmentRequest
{
    /**
     * @param  array<string, ?string>  $recipient  name, phone, division, district, area_unit_type (UPAZILA|THANA),
     *                                             area_unit_name, ward_unit_type (UNION|WARD), ward_unit_name,
     *                                             detailed_address, postal_code
     * @param  list<array{name: string, quantity: int}>  $items
     */
    public function __construct(
        public string $orderReference,
        public array $recipient,
        public array $items,
        public string $orderAmount,
        public string $codAmount,
        public int $weightGrams,
        public ?string $deliveryInstructions,
    ) {}
}
