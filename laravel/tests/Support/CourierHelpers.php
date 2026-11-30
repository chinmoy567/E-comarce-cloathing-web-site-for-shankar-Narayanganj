<?php

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Models\Courier;
use App\Models\Order;
use App\Services\Courier\CourierRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Spec 14 test helpers. Use with `uses(StaffHelpers::class, OrderStateHelpers::class, CourierHelpers::class)`.
 */
trait CourierHelpers
{
    protected FakeCourierAdapter $fake;

    /** Registers a scriptable courier "FAKECO" (adapter key "fake") and "FAKE2" (key "fake2"), and returns the first one's adapter. */
    protected function fakeCouriers(): FakeCourierAdapter
    {
        $this->fake = new FakeCourierAdapter('fake');
        $registry = app(CourierRegistry::class);
        $registry->register($this->fake);
        $registry->register(new FakeCourierAdapter('fake2'));

        Courier::query()->insertOrIgnore([
            ['code' => 'FAKECO', 'name' => 'Fake Express', 'adapter_key' => 'fake', 'is_enabled' => true, 'supports_cancel' => true, 'supports_reference_lookup' => false, 'display_order' => 30],
            ['code' => 'FAKE2', 'name' => 'Second Fake', 'adapter_key' => 'fake2', 'is_enabled' => true, 'supports_cancel' => true, 'supports_reference_lookup' => false, 'display_order' => 40],
        ]);

        return $this->fake;
    }

    /** An order ready to ship: CONFIRMED, and PAID_VERIFIED for bKash or PENDING_COLLECTION for COD. */
    protected function shippableOrder(PaymentMethod $method = PaymentMethod::COD, array $attributes = [], ?ShipmentStatus $shipment = null): Order
    {
        [$order] = $this->makeOrder(
            $method,
            OrderStatus::CONFIRMED,
            $method === PaymentMethod::BKASH ? PaymentStatus::PAID_VERIFIED : PaymentStatus::PENDING_COLLECTION,
            $shipment ?? ShipmentStatus::NOT_CREATED,
            attributes: $attributes,
        );

        return $order;
    }

    /** An order whose parcel exists at the courier (default: CREATED at the fake one). */
    protected function parcelOrder(ShipmentStatus $status = ShipmentStatus::CREATED, string $courier = 'FAKECO'): Order
    {
        [$order] = $this->makeOrder(PaymentMethod::COD, OrderStatus::PROCESSING, PaymentStatus::PENDING_COLLECTION, $status);
        $this->forceShipment($order, $status, ['courier' => $courier, 'courier_order_id' => 'CN-LIVE-1']);

        return $order;
    }

    protected function shipmentRow(Order $order): object
    {
        return DB::table('shipments')->where('order_id', $order->id)->first();
    }

    protected function shipUrl(Order $order, string $suffix = ''): string
    {
        return '/admin/orders/'.$order->order_number.'/shipment'.$suffix;
    }

    protected function courierCalls(Order $order, ?string $operation = null): int
    {
        $query = DB::table('courier_requests')->where('shipment_id', $this->shipmentRow($order)->id);

        return $operation === null ? $query->count() : $query->where('operation', $operation)->count();
    }
}
