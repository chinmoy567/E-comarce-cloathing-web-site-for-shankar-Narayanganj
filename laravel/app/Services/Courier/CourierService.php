<?php

namespace App\Services\Courier;

use App\Enums\CourierOperation;
use App\Models\Courier;
use App\Models\CourierRequest;
use App\Services\Courier\Contracts\CourierAdapter;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\Data\NormalizedTracking;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The courier service layer (04-courier §4.8, §4.9): Admin Panel, then Laravel, then THIS, then the provider adapter.
 * Controllers never touch an adapter. Every call is timed and recorded in `courier_requests` as a digest (never the
 * payload, which holds customer PII), and every failure leaves here as a CourierCallException whose message is safe to
 * show in the Order Panel.
 *
 * A create call is NEVER retried here: a timeout may mean the courier did create the parcel (§4.11).
 */
final class CourierService
{
    private const GENERIC_FAILURE = 'The courier could not complete the request. Please try again or choose another courier.';

    public function __construct(private readonly CourierRegistry $registry) {}

    public function adapterFor(Courier $courier): ?CourierAdapter
    {
        return $this->registry->get($courier->adapter_key);
    }

    public function isConfigured(Courier $courier): bool
    {
        return $this->adapterFor($courier)?->isConfigured() ?? false;
    }

    /** @return list<array{key: string, label: string, type: string}> */
    public function configSchema(Courier $courier): array
    {
        return $this->adapterFor($courier)?->configSchema() ?? [];
    }

    public function createShipment(Courier $courier, string $shipmentId, CourierShipmentRequest $request): CourierShipmentResult
    {
        return $this->call($courier, CourierOperation::CREATE, $shipmentId, $request, fn (CourierAdapter $a, array $cfg) => $a->createShipment($request, $cfg));
    }

    /** Detects an already created parcel before a retry. Null when the courier cannot be searched or has none. */
    public function findShipmentByReference(Courier $courier, string $shipmentId, string $orderReference): ?CourierShipmentResult
    {
        if (! $courier->supports_reference_lookup) {
            return null;
        }

        return $this->call($courier, CourierOperation::DETAILS, $shipmentId, ['orderReference' => $orderReference],
            fn (CourierAdapter $a, array $cfg) => $a->findShipmentByReference($orderReference, $cfg));
    }

    public function getShipmentDetails(Courier $courier, ?string $shipmentId, string $courierOrderId): NormalizedTracking
    {
        return $this->call($courier, CourierOperation::DETAILS, $shipmentId, ['courierOrderId' => $courierOrderId],
            fn (CourierAdapter $a, array $cfg) => $a->getShipmentDetails($courierOrderId, $cfg));
    }

    public function trackShipment(Courier $courier, ?string $shipmentId, string $courierOrderId): NormalizedTracking
    {
        return $this->call($courier, CourierOperation::TRACK, $shipmentId, ['courierOrderId' => $courierOrderId],
            fn (CourierAdapter $a, array $cfg) => $a->trackShipment($courierOrderId, $cfg));
    }

    public function cancelShipment(Courier $courier, string $shipmentId, string $courierOrderId): CancelResult
    {
        return $this->call($courier, CourierOperation::CANCEL, $shipmentId, ['courierOrderId' => $courierOrderId],
            fn (CourierAdapter $a, array $cfg) => $a->cancelShipment($courierOrderId, $cfg));
    }

    /**
     * @template T
     *
     * @param  Closure(CourierAdapter, array): T  $work
     * @return T
     */
    private function call(Courier $courier, CourierOperation $operation, ?string $shipmentId, mixed $payload, Closure $work): mixed
    {
        $adapter = $this->adapterFor($courier)
            ?? throw new CourierCallException('That courier is not available.', null, CourierCallException::NOT_CREATED);

        $started = hrtime(true);
        try {
            $result = $work($adapter, $courier->config ?? []);
        } catch (Throwable $e) {
            $safe = $e instanceof CourierCallException
                ? new CourierCallException(mb_substr($e->getMessage(), 0, 300), $e->httpStatus, $e->outcome, $e->unrecognizedStatus)
                // An unexpected exception says nothing about whether the courier acted: assume it may have.
                : new CourierCallException(self::GENERIC_FAILURE, null, CourierCallException::UNKNOWN);

            Log::warning('courier call failed', ['courier' => $courier->code, 'operation' => $operation->value, 'http_status' => $safe->httpStatus, 'outcome' => $safe->outcome]);
            $this->record($courier, $operation, $shipmentId, $payload, $safe->httpStatus, false, $safe->getMessage(), $started);

            throw $safe;
        }

        $this->record($courier, $operation, $shipmentId, $payload, null, true, null, $started);

        return $result;
    }

    private function record(Courier $courier, CourierOperation $operation, ?string $shipmentId, mixed $payload, ?int $httpStatus, bool $ok, ?string $error, int $started): void
    {
        try {
            CourierRequest::query()->create([
                'shipment_id' => $shipmentId,
                'courier_code' => $courier->code,
                'operation' => $operation,
                // A hash of the outbound payload, never the payload itself (it holds the customer's name, phone and address).
                'request_digest' => hash('sha256', (string) json_encode($payload)),
                'http_status' => $httpStatus,
                'succeeded' => $ok,
                'error_message' => $error,
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ]);
        } catch (Throwable $e) {
            // The audit row must never turn a good parcel into a failure.
            Log::error('failed to record courier request', ['error' => $e->getMessage()]);
        }
    }
}
