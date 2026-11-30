<?php

namespace Tests\Support;

use App\Enums\ShipmentStatus;
use App\Services\Courier\Contracts\CourierAdapter;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\Data\NormalizedTracking;
use Closure;

/**
 * A scriptable courier for the shipment-service tests: it records every call and returns what the test says. It is a
 * third registry entry (key "fake"), which is itself the proof that a new courier needs no change to order management.
 */
final class FakeCourierAdapter implements CourierAdapter
{
    /** @var list<CourierShipmentRequest> */
    public array $created = [];

    /** @var list<string> */
    public array $lookups = [];

    /** @var list<string> */
    public array $cancelled = [];

    /** @var Closure(CourierShipmentRequest): CourierShipmentResult|null */
    public ?Closure $onCreate = null;

    public ?CourierShipmentResult $existingParcel = null;

    public ?CourierCallException $lookupFails = null;

    public ?NormalizedTracking $details = null;

    public ?CourierCallException $detailsFail = null;

    public CancelResult $cancelResult;

    public ?CourierCallException $cancelFails = null;

    private int $counter = 0;

    public function __construct(private readonly string $adapterKey = 'fake')
    {
        $this->cancelResult = new CancelResult(true);
    }

    public function key(): string
    {
        return $this->adapterKey;
    }

    public function configSchema(): array
    {
        return [['key' => 'default_zone', 'label' => 'Default zone', 'type' => 'string'], ['key' => 'max_parcels', 'label' => 'Max parcels', 'type' => 'number']];
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createShipment(CourierShipmentRequest $request, array $config = []): CourierShipmentResult
    {
        $this->created[] = $request;

        return $this->onCreate !== null
            ? ($this->onCreate)($request)
            : new CourierShipmentResult('CN'.str_pad((string) ++$this->counter, 6, '0', STR_PAD_LEFT), null, 'raw');
    }

    public function findShipmentByReference(string $orderReference, array $config = []): ?CourierShipmentResult
    {
        $this->lookups[] = $orderReference;
        if ($this->lookupFails !== null) {
            throw $this->lookupFails;
        }

        return $this->existingParcel;
    }

    public function getShipmentDetails(string $courierOrderId, array $config = []): NormalizedTracking
    {
        if ($this->detailsFail !== null) {
            throw $this->detailsFail;
        }

        return $this->details ?? new NormalizedTracking(ShipmentStatus::CREATED);
    }

    public function trackShipment(string $courierOrderId, array $config = []): NormalizedTracking
    {
        return $this->getShipmentDetails($courierOrderId, $config);
    }

    public function cancelShipment(string $courierOrderId, array $config = []): CancelResult
    {
        $this->cancelled[] = $courierOrderId;
        if ($this->cancelFails !== null) {
            throw $this->cancelFails;
        }

        return $this->cancelResult;
    }
}
