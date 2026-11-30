<?php

namespace App\Services\Courier;

use App\Services\Courier\Contracts\CourierAdapter;

/**
 * Maps couriers.adapter_key to the adapter class that handles it. The courier LIST is data (the `couriers` table,
 * 04-courier §4.9); this only says which code serves a row. Adding a courier = one adapter class registered in
 * AppServiceProvider plus a `couriers` row: no enum, no migration, no order-management change.
 */
final class CourierRegistry
{
    /** @var array<string, CourierAdapter> */
    private array $adapters = [];

    public function register(CourierAdapter $adapter): void
    {
        $this->adapters[$adapter->key()] = $adapter;
    }

    public function get(string $adapterKey): ?CourierAdapter
    {
        return $this->adapters[$adapterKey] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->adapters);
    }
}
