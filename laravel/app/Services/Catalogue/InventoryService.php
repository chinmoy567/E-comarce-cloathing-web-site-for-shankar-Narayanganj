<?php

namespace App\Services\Catalogue;

use App\Enums\ActorType;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The atomic stock primitives (spec 05, 05-admin-operations §5.1). Spec 12 calls them from
 * inside the order state-transition transaction; nothing here decides WHEN stock moves.
 *
 * Rules that must not be relaxed:
 *  - decrement is one conditional UPDATE per variant (`... WHERE stock_quantity >= ?`), never
 *    read-then-write, so two confirmations cannot both take the last unit;
 *  - items are sorted by variant id before the first UPDATE, so every transaction takes row
 *    locks in the same global order and two orders sharing variants cannot deadlock;
 *  - both methods must run inside the caller's transaction (they never open their own), so a
 *    shortage on any line rolls the whole order back: never a partial decrement.
 */
final class InventoryService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Check-and-decrement every line. Returns StockResult::insufficient() when any line is short;
     * the caller rolls its transaction back. Lines that did succeed in this call are NOT undone
     * here, which is why the caller's rollback is part of the contract.
     *
     * @param  list<array{variant_id: string, quantity: int}>  $items
     */
    public function decrementStock(array $items, string $orderId, ?string $actorUserId): StockResult
    {
        $this->assertInTransaction();

        $shortages = [];
        foreach ($this->sorted($this->merged($items)) as $variantId => $quantity) {
            $affected = DB::update(
                'UPDATE product_variants SET stock_quantity = stock_quantity - ?, updated_at = ? WHERE id = ? AND stock_quantity >= ?',
                [$quantity, now()->format('Y-m-d H:i:s.u'), $variantId, $quantity],
            );

            if ($affected === 0) {
                // Missing variant or too little stock: report what is really there (0 when missing).
                $available = (int) (DB::table('product_variants')->where('id', $variantId)->value('stock_quantity') ?? 0);
                $shortages[] = ['variant_id' => $variantId, 'available' => $available, 'requested' => $quantity];

                continue;
            }

            $new = (int) DB::table('product_variants')->where('id', $variantId)->value('stock_quantity');
            $this->record($variantId, 'stock_decrement', $new + $quantity, $new, "order {$orderId}", $actorUserId, $orderId);
        }

        return $shortages === [] ? StockResult::ok() : StockResult::insufficient($shortages);
    }

    /**
     * The one uniform restoration rule (§5.1): spec 12 calls it for any entry into CANCELLED or
     * RETURNED from a state at or after CONFIRMED. Unconditional add, same lock order.
     *
     * @param  list<array{variant_id: string, quantity: int}>  $items
     */
    public function restoreStock(array $items, string $orderId, string $reason, ?string $actorUserId): void
    {
        $this->assertInTransaction();

        foreach ($this->sorted($this->merged($items)) as $variantId => $quantity) {
            $affected = DB::update(
                'UPDATE product_variants SET stock_quantity = stock_quantity + ?, updated_at = ? WHERE id = ?',
                [$quantity, now()->format('Y-m-d H:i:s.u'), $variantId],
            );

            if ($affected === 0) {
                continue; // the variant no longer exists: nothing to restore or audit
            }

            $new = (int) DB::table('product_variants')->where('id', $variantId)->value('stock_quantity');
            $this->record($variantId, 'stock_restore', $new - $quantity, $new, $reason, $actorUserId, $orderId);
        }
    }

    /**
     * Manual adjustment from the back office: set the quantity, with a mandatory reason, so an
     * unexplained inventory change cannot be made. Locks the row, so two adjustments serialize.
     * Opens its own transaction, because it is not part of an order.
     *
     * @return array{previous: int, current: int}|null null when the variant does not exist
     */
    public function adjustStock(string $variantId, int $quantity, string $reason, string $actorUserId): ?array
    {
        return DB::transaction(function () use ($variantId, $quantity, $reason, $actorUserId) {
            $previous = DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->value('stock_quantity');
            if ($previous === null) {
                return null;
            }

            DB::update(
                'UPDATE product_variants SET stock_quantity = ?, updated_at = ? WHERE id = ?',
                [$quantity, now()->format('Y-m-d H:i:s.u'), $variantId],
            );
            $this->record($variantId, 'stock_adjust', (int) $previous, $quantity, $reason, $actorUserId, null);

            return ['previous' => (int) $previous, 'current' => $quantity];
        });
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Stock must be changed inside the caller\'s transaction.');
        }
    }

    /**
     * Two lines for one variant become one line, so the shortage check sees the real total.
     *
     * @param  list<array{variant_id: string, quantity: int}>  $items
     * @return array<string, int>
     */
    private function merged(array $items): array
    {
        $totals = [];
        foreach ($items as $item) {
            $totals[$item['variant_id']] = ($totals[$item['variant_id']] ?? 0) + (int) $item['quantity'];
        }

        return $totals;
    }

    /** Lock order: ascending variant id. Dropping this sort re-introduces deadlocks. */
    private function sorted(array $totals): array
    {
        ksort($totals, SORT_STRING);

        return $totals;
    }

    private function record(string $variantId, string $action, int $previous, int $new, string $reason, ?string $actorUserId, ?string $orderId): void
    {
        $this->audit->append([
            'entity_type' => 'product_variant',
            'entity_id' => $variantId,
            'action' => $action,
            'previous_value' => ['stock_quantity' => $previous],
            'new_value' => array_filter(['stock_quantity' => $new, 'order_id' => $orderId], fn ($v) => $v !== null),
            'reason' => $reason,
            'actor_user_id' => $actorUserId,
            'actor_type' => $actorUserId !== null ? ActorType::USER : ActorType::SYSTEM,
        ]);
    }
}
