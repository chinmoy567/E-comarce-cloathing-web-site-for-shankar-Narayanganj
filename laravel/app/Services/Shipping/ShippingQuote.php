<?php

namespace App\Services\Shipping;

/** The answer of computeShipping() (spec 21). Money values are decimal(12,2) strings. */
final readonly class ShippingQuote
{
    public function __construct(
        public string $zoneCode,
        public string $zoneName,
        public string $amount,
        public bool $freeShippingApplied,
        public ?string $freeShippingRemaining,
    ) {}

    /** What the storefront may see: never the internal zone code. */
    public function toPublic(): array
    {
        return [
            'zoneName' => $this->zoneName,
            'amount' => $this->amount,
            'freeShippingApplied' => $this->freeShippingApplied,
            'freeShippingRemaining' => $this->freeShippingRemaining,
        ];
    }
}
