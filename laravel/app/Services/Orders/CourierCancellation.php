<?php

namespace App\Services\Orders;

/** Result of asking a courier to cancel a parcel (CourierCancellationPort). */
final readonly class CourierCancellation
{
    private function __construct(public bool $cancelled, public ?string $reason) {}

    public static function ok(): self
    {
        return new self(true, null);
    }

    public static function failed(string $reason): self
    {
        return new self(false, $reason);
    }
}
