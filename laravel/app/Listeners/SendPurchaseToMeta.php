<?php

namespace App\Listeners;

use App\Events\OrderConfirmed;
use App\Jobs\SendMetaEvent;
use App\Models\Order;
use App\Services\Meta\PurchaseEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Purchase subscriber (08-analytics-meta 6.3). OrderStateMachine dispatches OrderConfirmed once, after commit, and only
 * on the write that sets order_status = CONFIRMED. Verifying a payment, placing an order, cancelling and returning never
 * reach this class. A failure here is logged and swallowed: it must never touch the confirmed order (6.8).
 *
 * The listener only queues the send. The job claims the (order, pixel) slot in meta_event_log before each call, and the
 * unique purchase_once_key index makes a second Purchase for the same order and pixel impossible.
 */
final class SendPurchaseToMeta
{
    public function __construct(private readonly PurchaseEvent $purchase) {}

    public function handle(OrderConfirmed $event): void
    {
        try {
            $order = Order::query()->with(['items', 'customer'])->find($event->orderId);
            if ($order === null) {
                return;
            }

            ['payload' => $payload, 'user' => $user] = $this->purchase->build($order);

            SendMetaEvent::dispatch($payload, $user->toArray(), $order->id, (string) $order->total_amount, true);
        } catch (Throwable $e) {
            Log::error('failed to queue meta purchase event', ['order_id' => $event->orderId, 'error' => $e::class]);
        }
    }
}
