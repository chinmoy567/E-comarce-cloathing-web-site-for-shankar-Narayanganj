<?php

namespace App\Services\Courier;

use App\Enums\ShipmentStatus;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;

/**
 * The public Track Order lookup (spec 15, 04-courier §4.14 and §4.16). The key is the courier's Order ID / Tracking ID
 * (shipments.courier_order_id), never the store Order Number (§4.15), and the answer is shipment status only (§4.14.6).
 *
 * The one projection in track() is the only serializer, so a new internal field cannot leak by default. An unknown id,
 * an id whose parcel is not yet at the courier, and an id shared by two couriers all return the SAME generic answer, so
 * the endpoint cannot be used to enumerate valid identifiers.
 */
final class TrackOrderService
{
    public const GENERIC = 'Tracking information could not be found. Please check your Order ID / Tracking ID and try again.';

    public const NOT_AVAILABLE_YET = 'Shipment tracking is not available yet. Your order has been confirmed and is being prepared for shipment. You will be able to track it here once it has been handed to the courier.';

    /** A parcel exists at the courier from CREATED on; before that no tracking is shown (§4.14.4). */
    private const TRACKABLE = [
        ShipmentStatus::CREATED, ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY,
        ShipmentStatus::DELIVERED, ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNED,
    ];

    public function __construct(private readonly CourierStatusSync $sync) {}

    /**
     * @return array{found: true, ...}|array{found: false, reason: 'GENERIC'|'NOT_AVAILABLE_YET', message: string}
     */
    public function lookup(string $identifier): array
    {
        $matches = Shipment::query()
            ->where('courier_order_id', $identifier)
            ->whereIn('shipment_status', array_map(fn ($s) => $s->value, self::TRACKABLE))
            ->limit(2)->get();

        // Two couriers issuing the same string is possible in principle: guessing would be wrong, silence is safe.
        if ($matches->count() === 1) {
            return $this->track($matches->first());
        }
        if ($matches->count() === 0 && $this->isOrderWithoutShipment($identifier)) {
            return ['found' => false, 'reason' => 'NOT_AVAILABLE_YET', 'message' => self::NOT_AVAILABLE_YET];
        }

        return ['found' => false, 'reason' => 'GENERIC', 'message' => self::GENERIC];
    }

    /**
     * §4.14.4 vs §4.16: the honest "not available yet" answer is given ONLY for a real store Order Number that has no
     * parcel at the courier. It discloses no order detail; every other miss stays generic.
     */
    private function isOrderWithoutShipment(string $identifier): bool
    {
        $order = Order::query()->where('order_number', strtoupper($identifier))->first(['id']);
        if ($order === null) {
            return false;
        }
        $shipment = Shipment::query()->where('order_id', $order->id)->first(['shipment_status', 'courier_order_id']);

        return $shipment === null || ! in_array($shipment->shipment_status, self::TRACKABLE, true);
    }

    /** @return array<string, mixed> */
    private function track(Shipment $shipment): array
    {
        // At most once per TTL per shipment; otherwise the stored snapshot is served (the endpoint is no free proxy).
        $this->sync->refresh($shipment);
        $shipment->refresh();

        $courier = Courier::query()->find($shipment->courier);
        $order = Order::query()->find($shipment->order_id, ['district', 'area_unit_name']);

        return [
            'found' => true,
            'trackingId' => $shipment->courier_order_id,
            'courierName' => $courier?->name ?? (string) $shipment->courier,
            'shipmentStatus' => $shipment->shipment_status,
            'events' => $this->events($shipment),
            'estimatedDeliveryAt' => $shipment->last_estimated_delivery,
            // District plus the Upazila/Thana name: enough to recognise a parcel, not a street address (§4.16).
            'deliveryAreaSummary' => $shipment->last_delivery_area ?: $this->areaSummary($order),
            'courierTrackingUrl' => $this->safeUrl($shipment->tracking_url ?: ShipmentService::trackingUrl($courier?->tracking_url_template, (string) $shipment->courier_order_id, null)),
        ];
    }

    /** @return list<array{status: ShipmentStatus, occurredAt: ?string, description: string}> only what the courier reported */
    private function events(Shipment $shipment): array
    {
        $out = [];
        foreach (array_slice((array) $shipment->last_events, -30) as $event) {
            $status = ShipmentStatus::tryFrom((string) ($event['status'] ?? ''));
            if ($status === null) {
                continue;
            }
            $out[] = ['status' => $status, 'occurredAt' => $event['occurred_at'] ?? null, 'description' => (string) ($event['description'] ?? '')];
        }

        return $out;
    }

    private function areaSummary(?Order $order): ?string
    {
        $parts = array_filter([$order?->area_unit_name, $order?->district]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /** A tracking link is shown only when it is a plain https URL (the view adds rel="noopener noreferrer"). */
    private function safeUrl(?string $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
