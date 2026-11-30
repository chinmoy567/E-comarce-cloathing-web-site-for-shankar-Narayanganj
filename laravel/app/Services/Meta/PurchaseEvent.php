<?php

namespace App\Services\Meta;

use App\Models\Order;
use App\Support\MetaEventContract;
use App\Enums\MetaEvent;

/**
 * The Purchase event (08-analytics-meta 6.3), built from the stored order only: a guest order and a registered
 * customer's order take the same path and produce the same shape (6.5). The value is orders.total_amount, the
 * coupon-discounted total including shipping (10-coupon 8.15c), never anything the client sent. Identifiers are hashed
 * by MetaUserData. The bKash Transaction ID, payment proof, passwords and tokens are never read.
 */
final class PurchaseEvent
{
    /**
     * The content fields shared by the CAPI copy and the browser Pixel copy, so Meta sees identical content and
     * deduplicates on event_id + event_name (6.4). The ids are the variant (or product) ids the storefront uses in
     * AddToCart.
     *
     * @param  iterable<\App\Models\OrderItem>  $items
     * @return array{content_type: string, content_ids: list<string>, contents: list<array{id: string, quantity: int, item_price: float}>, num_items: int}
     */
    public static function contentsOf(iterable $items): array
    {
        $ids = [];
        $contents = [];
        $count = 0;
        foreach ($items as $item) {
            $id = (string) ($item->product_variant_id ?? $item->product_id);
            $ids[] = $id;
            $contents[] = ['id' => $id, 'quantity' => (int) $item->quantity, 'item_price' => (float) $item->unit_price];
            $count += (int) $item->quantity;
        }

        return ['content_type' => 'product', 'content_ids' => $ids, 'contents' => $contents, 'num_items' => $count];
    }

    /** @return array{payload: array<string, mixed>, user: MetaUserData} */
    public function build(Order $order): array
    {
        $order->loadMissing(['items', 'customer']);

        $parts = preg_split('/\s+/', trim((string) $order->full_name), 2, PREG_SPLIT_NO_EMPTY) ?: [];

        $user = MetaUserData::from(
            email: $order->customer?->email,
            phone: $order->phone_number,
            firstName: $parts[0] ?? null,
            lastName: $parts[1] ?? null,
        );

        $payload = [
            'event_name' => MetaEvent::PURCHASE->value,
            'event_id' => MetaEventContract::purchaseEventId($order->order_number),
            'event_time' => time(),
            'event_source_url' => rtrim((string) config('app.url'), '/'),
            ...self::contentsOf($order->items),
            'value' => (float) $order->total_amount,
            'currency' => MetaEventContract::CURRENCY,
        ];

        return ['payload' => $payload, 'user' => $user];
    }
}
