<?php

namespace App\Services\Orders;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StatusField;
use App\Exceptions\ValidationFailed;
use App\Models\Courier;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Services\Courier\ShipmentService;
use App\Services\Meta\PurchaseEvent;
use App\Support\MetaEventContract;
use App\Support\Phone;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * What a customer may see of an order (spec 15, 02-customer §2.6 and §2.9.5 to §2.9.7): the guest Order Number + phone
 * lookup and the registered customer's own history. The two present() projections are the only serializers, so an
 * admin note, a risk result, a payment proof reference, a full Transaction ID or an internal id cannot leak by default.
 *
 * The guest lookup matches the PAIR in one query and every failure (unknown number, wrong phone, malformed input)
 * returns the same answer, so it cannot enumerate valid order numbers.
 */
final class CustomerOrderService
{
    public const NOT_FOUND = 'We could not find an order matching those details.';

    /** A parcel exists at the courier from CREATED on (§4.14.5: before that, "Not yet created"). */
    private const SHIPPED_OR_LATER = [
        ShipmentStatus::CREATED, ShipmentStatus::SHIPPED, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY,
        ShipmentStatus::DELIVERED, ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNED,
    ];

    /** @return array<string, mixed>|null null for every kind of miss */
    public function guestLookup(string $orderNumber, string $phone): ?array
    {
        try {
            $normalized = Phone::normalize($phone);
        } catch (ValidationFailed) {
            return null;
        }

        $order = Order::query()
            ->with(['items', 'shipment'])
            ->where('order_number', strtoupper(trim($orderNumber)))
            ->where('phone_number', $normalized)
            ->first();

        return $order === null ? null : $this->present($order, withFullAddress: false);
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> the signed-in customer's own orders, newest first */
    public function history(string $customerId, int $perPage): LengthAwarePaginator
    {
        return Order::query()
            ->with(['shipment:id,order_id,shipment_status'])
            ->withCount('items')
            ->where('customer_id', $customerId)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (Order $o) => [
                'orderNumber' => $o->order_number,
                'placedAt' => $o->created_at,
                'paymentMethod' => $o->payment_method,
                'orderStatus' => $o->order_status,
                'paymentStatus' => $o->payment_status,
                'shipmentStatus' => $o->shipment?->shipment_status ?? ShipmentStatus::NOT_CREATED,
                'totalAmount' => $o->total_amount,
                'itemCount' => (int) $o->items_count,
            ]);
    }

    /** @return array<string, mixed>|null null when the number is not this customer's (the same as when it does not exist) */
    public function detailFor(string $customerId, string $orderNumber): ?array
    {
        $order = Order::query()->with(['items', 'shipment'])
            ->where('customer_id', $customerId)->where('order_number', strtoupper(trim($orderNumber)))->first();

        return $order === null ? null : $this->present($order, withFullAddress: true);
    }

    /** @return array<string, mixed> */
    private function present(Order $order, bool $withFullAddress): array
    {
        $shipment = $order->shipment;
        $status = $shipment?->shipment_status ?? ShipmentStatus::NOT_CREATED;
        $hasParcel = $shipment !== null && $shipment->courier_order_id !== null && in_array($status, self::SHIPPED_OR_LATER, true);
        $courier = $hasParcel ? Courier::query()->find($shipment->courier) : null;

        $view = [
            'orderNumber' => $order->order_number,
            'placedAt' => $order->created_at,
            'orderStatus' => $order->order_status,
            'paymentStatus' => $order->payment_status,
            'shipmentStatus' => $status,
            'paymentMethod' => $order->payment_method,
            'amounts' => [
                'subtotal' => $order->subtotal,
                'discountAmount' => $order->discount_amount ?? '0.00',
                'shippingAmount' => $order->shipping_amount,
                'totalAmount' => $order->total_amount,
            ],
            'appliedCouponCode' => $order->coupon_code,
            'items' => $order->items->map(fn ($i) => [
                'productName' => $i->product_name,
                'variantLabel' => $i->variant_description,
                'quantity' => (int) $i->quantity,
                'unitPrice' => $i->unit_price,
                'lineTotal' => $i->line_total,
            ])->all(),
            // A summary, not the stored address: district and area only on the guest lookup (§2.9.6).
            'deliveryAddressSummary' => implode(', ', array_filter([$order->area_unit_name, $order->district])),
            'shipment' => $hasParcel ? [
                'courierName' => $courier?->name ?? (string) $shipment->courier,
                'trackingId' => $shipment->courier_order_id,
                'shipmentStatus' => $status,
                'trackingUrl' => $this->safeUrl($shipment->tracking_url ?: ShipmentService::trackingUrl($courier?->tracking_url_template, (string) $shipment->courier_order_id, null)),
            ] : null,
            // Derived here, never decided in the view (spec 11 resubmission: bKash, pending or rejected).
            'paymentResubmissionAllowed' => $order->payment_method === PaymentMethod::BKASH
                && in_array($order->payment_status, [PaymentStatus::PENDING_VERIFICATION, PaymentStatus::REJECTED], true),
            'statusHistory' => $this->history_for($order),
            'purchaseEventId' => $this->purchaseEventId($order),
            'purchasePixel' => $this->purchasePixel($order),
            // §4.14.5: the Track Order action reflects whether a parcel exists, nothing more.
            'trackOrder' => ['available' => $hasParcel, 'trackingId' => $hasParcel ? $shipment->courier_order_id : null],
        ];

        if ($withFullAddress) {
            $view['deliveryAddress'] = implode(', ', array_filter([
                $order->full_name, $order->detailed_address, $order->ward_unit_name, $order->area_unit_name,
                $order->district, $order->division, $order->postal_code,
            ]));
        }

        return $view;
    }

    /** @return list<array{kind: string, status: string, occurredAt: \DateTimeInterface}> status and time only: no actor, reason, note or id */
    private function history_for(Order $order): array
    {
        $hidden = [ShipmentStatus::NOT_CREATED->value, ShipmentStatus::CREATING->value, ShipmentStatus::CREATION_FAILED->value];

        return OrderStatusHistory::query()->where('order_id', $order->id)
            ->orderBy('created_at')->orderBy('id')->get(['status_field', 'new_status', 'created_at'])
            ->reject(fn ($h) => $h->status_field === StatusField::SHIPMENT_STATUS && in_array($h->new_status, $hidden, true))
            ->map(fn ($h) => [
                'kind' => match ($h->status_field) {
                    StatusField::ORDER_STATUS => 'ORDER',
                    StatusField::PAYMENT_STATUS => 'PAYMENT',
                    default => 'SHIPMENT',
                },
                'status' => $h->new_status,
                'occurredAt' => $h->created_at,
            ])->values()->all();
    }

    /** spec 18: the deterministic Meta Purchase id, only once the order has reached CONFIRMED. */
    private function purchaseEventId(Order $order): ?string
    {
        $confirmed = OrderStatusHistory::query()->where('order_id', $order->id)
            ->where('status_field', StatusField::ORDER_STATUS->value)->where('new_status', 'CONFIRMED')->exists();

        return $confirmed ? MetaEventContract::purchaseEventId($order->order_number) : null;
    }

    /**
     * spec 18: what the browser needs to fire the Pixel copy of Purchase with the id the Conversions API copy used. Null
     * until the order has been CONFIRMED. The value is the stored, discounted total; the browser adds up nothing.
     *
     * @return array{eventId: string, params: array<string, mixed>}|null
     */
    private function purchasePixel(Order $order): ?array
    {
        $eventId = $this->purchaseEventId($order);
        if ($eventId === null) {
            return null;
        }

        return [
            'eventId' => $eventId,
            'params' => PurchaseEvent::contentsOf($order->items) + ['value' => (float) $order->total_amount, 'currency' => MetaEventContract::CURRENCY],
        ];
    }

    private function safeUrl(?string $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
