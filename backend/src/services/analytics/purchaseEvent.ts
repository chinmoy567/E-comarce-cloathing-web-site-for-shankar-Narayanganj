import { CURRENCY, META_EVENTS, type MetaEventPayload } from '@shared/analytics';
import { getEnv } from '../../config/env.js';
import { logger } from '../../lib/logger.js';
import { withTransaction } from '../../lib/transaction.js';
import * as orderItemsRepository from '../../repositories/orderItems.repository.js';
import * as ordersRepository from '../../repositories/orders.repository.js';
import { sendMetaCapiEvent } from './metaCapi.js';
import { buildMetaUserData } from './metaUserData.js';

/**
 * Purchase event (08-analytics-meta §6.3): fired exactly once, only after the
 * write that sets `orderStatus` to CONFIRMED has committed. Called from
 * `confirmOrder` — the single place that performs that transition.
 *
 * Value is the order's stored, coupon-discounted `total_amount` (§6.3, §8.15c),
 * never anything client-supplied. Customer identifiers are hashed by
 * `buildMetaUserData`; bKash Transaction IDs and payment proofs are never read.
 * Fire-and-forget: a Meta failure must never affect the confirmation (§6.8), and
 * the `meta_event_log` unique index is the second guard against a duplicate.
 */
/** Deterministic Purchase event_id; uses the order number, never the internal id. */
export function purchaseEventIdFor(orderNumber: string): string {
  return `purchase:${orderNumber}`;
}

/** The Purchase content fields, shared by the CAPI copy and the browser Pixel copy. */
export type PurchaseContents = {
  content_type: 'product';
  content_ids: string[];
  contents: { id: string; quantity: number; item_price: number }[];
  num_items: number;
};

/**
 * Builds the Purchase content fields from stored order lines. The CAPI copy and the order
 * view (which feeds the browser Pixel copy) both use this, so the two copies Meta receives
 * carry identical content and deduplicate on event_id + event_name (§6.4). The ids are the
 * public catalogue variant/product ids the storefront already uses in ViewContent/AddToCart.
 */
export function purchaseContentsOf(
  items: { product_id: string; product_variant_id: string | null; quantity: number; unitPrice: number }[],
): PurchaseContents {
  return {
    content_type: 'product',
    content_ids: items.map((i) => i.product_variant_id ?? i.product_id),
    contents: items.map((i) => ({
      id: i.product_variant_id ?? i.product_id,
      quantity: i.quantity,
      item_price: i.unitPrice,
    })),
    num_items: items.reduce((sum, i) => sum + i.quantity, 0),
  };
}

export function emitPurchaseForOrder(orderId: string): void {
  void (async () => {
    try {
      const data = await withTransaction(async (client) => {
        const order = await ordersRepository.getOrderById(orderId, { db: client });
        if (!order) return null;
        const items = await orderItemsRepository.listByOrderId(client, orderId);
        const { rows } = await client.query<{ email: string | null }>(
          'SELECT email FROM customers WHERE id = $1',
          [order.customer_id],
        );
        return { order, items, email: rows[0]?.email ?? undefined };
      });
      if (!data) return;

      const { order, items, email } = data;
      const [firstName, ...rest] = (order.full_name ?? '').trim().split(/\s+/);
      const user = buildMetaUserData({
        email,
        phone: order.phone_number ?? undefined,
        firstName: firstName || undefined,
        lastName: rest.length ? rest.join(' ') : undefined,
      });

      const payload: MetaEventPayload = {
        event_name: META_EVENTS.PURCHASE,
        event_id: purchaseEventIdFor(order.order_number),
        event_time: Math.floor(Date.now() / 1000),
        event_source_url: getEnv().PUBLIC_SITE_URL,
        ...purchaseContentsOf(items),
        value: order.total_amount,
        currency: CURRENCY,
      };

      // exactlyOnce: the sender claims the (order, pixel) slot BEFORE each send (§6.3), so a
      // second emission loses the unique-index race and makes no outbound call.
      await sendMetaCapiEvent(payload, user, { orderId: order.id, valueAmount: order.total_amount, exactlyOnce: true });
    } catch (err) {
      logger.error(
        { orderId, error: err instanceof Error ? err.message : String(err) },
        'failed to emit meta purchase event',
      );
    }
  })();
}
