<?php

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\TransitionContext;
use Illuminate\Support\Facades\DB;

/**
 * Spec 12 test helpers. Test fixtures need an order in an arbitrary state without walking there, so they set the
 * same trigger marker the state machine sets. Production code never does this outside OrderStateMachine.
 */
trait OrderStateHelpers
{
    protected function machine(): OrderStateMachine
    {
        return app(OrderStateMachine::class);
    }

    protected function admin(): User
    {
        return $this->admin ??= User::factory()->admin()->create();
    }

    /** A Manager holding exactly these permission keys. */
    protected function managerWith(string ...$keys): User
    {
        $manager = User::factory()->create();
        foreach ($keys as $key) {
            app(PermissionService::class)->grant($manager->id, $key, $this->admin()->id);
        }

        return $manager;
    }

    protected function asAdmin(?string $reason = null, array $related = []): TransitionContext
    {
        return TransitionContext::user($this->admin(), $reason, $related);
    }

    /**
     * An order with one line (variant stock set by $stock), a shipment, and the given statuses written directly.
     *
     * @return array{0: Order, 1: ProductVariant}
     */
    protected function makeOrder(
        PaymentMethod $method = PaymentMethod::BKASH,
        ?OrderStatus $order = null,
        ?PaymentStatus $payment = null,
        ShipmentStatus $shipment = ShipmentStatus::NOT_CREATED,
        int $quantity = 2,
        int $stock = 10,
        array $attributes = [],
    ): array {
        $factory = Order::factory();
        $record = ($method === PaymentMethod::COD ? $factory->cod() : $factory)->create($attributes);

        $variant = ProductVariant::factory()->create(['stock_quantity' => $stock]);
        OrderItem::factory()->create([
            'order_id' => $record->id, 'product_variant_id' => $variant->id, 'product_id' => $variant->product_id,
            'quantity' => $quantity, 'line_total' => (string) (500 * $quantity).'.00',
        ]);
        Shipment::query()->forceCreate(['order_id' => $record->id, 'shipment_status' => $shipment]);

        $this->forceStatuses($record, $order, $payment);

        return [$record->refresh(), $variant];
    }

    protected function forceStatuses(Order $order, ?OrderStatus $status, ?PaymentStatus $payment): void
    {
        $this->withMarker(function () use ($order, $status, $payment) {
            $columns = array_filter([
                'order_status' => $status?->value,
                'payment_status' => $payment?->value,
            ]);
            if ($columns !== []) {
                DB::table('orders')->where('id', $order->id)->update($columns);
            }
        });
    }

    protected function forceShipment(Order $order, ShipmentStatus $status, array $extra = []): void
    {
        $this->withMarker(fn () => DB::table('shipments')->where('order_id', $order->id)
            ->update(['shipment_status' => $status->value] + $extra));
    }

    protected function withMarker(\Closure $write): void
    {
        DB::statement('SET @frabrilike_transition_ctx = 1');
        try {
            $write();
        } finally {
            DB::statement('SET @frabrilike_transition_ctx = NULL');
        }
    }

    /** @return array{order: string, payment: string, shipment: string} */
    protected function statuses(Order $order): array
    {
        return [
            'order' => (string) DB::table('orders')->where('id', $order->id)->value('order_status'),
            'payment' => (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'shipment' => (string) DB::table('shipments')->where('order_id', $order->id)->value('shipment_status'),
        ];
    }

    protected function stock(ProductVariant $variant): int
    {
        return (int) DB::table('product_variants')->where('id', $variant->id)->value('stock_quantity');
    }

    protected function historyCount(Order $order): int
    {
        return DB::table('order_status_history')->where('order_id', $order->id)->count();
    }
}
