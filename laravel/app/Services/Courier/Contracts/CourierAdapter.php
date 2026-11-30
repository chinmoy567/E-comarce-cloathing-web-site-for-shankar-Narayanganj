<?php

namespace App\Services\Courier\Contracts;

use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\Data\NormalizedTracking;

/**
 * The one contract every courier implements (04-courier §4.9): the same four operations with the same input and return
 * shapes. Provider fields and statuses are normalized INSIDE the adapter, so the rest of the system never needs to know
 * which courier handled a parcel. A third courier is one class implementing this plus a `couriers` row.
 *
 * Every method throws CourierCallException with a sanitized message on failure. $config is the courier row's
 * non-secret settings; credentials come from .env inside the adapter and never leave it.
 */
interface CourierAdapter
{
    /** The couriers.adapter_key this class handles. */
    public function key(): string;

    /** @return list<array{key: string, label: string, type: string}> non-secret settings it reads from couriers.config ('string' or 'number') */
    public function configSchema(): array;

    /** True when the env credentials are present. Never exposes a value. */
    public function isConfigured(): bool;

    /** @throws CourierCallException */
    public function createShipment(CourierShipmentRequest $request, array $config = []): CourierShipmentResult;

    /**
     * Finds a parcel by our order reference to detect an already created one before a retry. Only meaningful when the
     * courier row has supports_reference_lookup; an adapter without it returns null.
     *
     * @throws CourierCallException
     */
    public function findShipmentByReference(string $orderReference, array $config = []): ?CourierShipmentResult;

    /** @throws CourierCallException */
    public function getShipmentDetails(string $courierOrderId, array $config = []): NormalizedTracking;

    /** @throws CourierCallException */
    public function trackShipment(string $courierOrderId, array $config = []): NormalizedTracking;

    /** @throws CourierCallException */
    public function cancelShipment(string $courierOrderId, array $config = []): CancelResult;
}
