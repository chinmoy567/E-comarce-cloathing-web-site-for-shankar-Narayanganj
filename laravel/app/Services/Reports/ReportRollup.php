<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Daily sales rollup refresh (spec 20). Recomputes each Asia/Dhaka day in the window from `orders`: recomputed, never
 * incremented, so a re-run is idempotent and a late cancellation is picked up on the next run. Run by the scheduler
 * (reports:refresh), never by a request (11-security-hardening §11.4). A cache lock stops two overlapping runs doing the
 * same work twice; the skipped run simply returns.
 *
 * The Dhaka day of an order is its created_at + 6 hours (Dhaka is UTC+6 with no daylight saving), grouped in one query
 * over the UTC window of the range, so no MySQL time-zone tables are needed.
 */
final class ReportRollup
{
    private const LOCK = 'reports:refresh';

    public static function defaultRange(?int $windowDays = null): ReportRange
    {
        return ReportRange::lastDays($windowDays ?? (int) config('frabrilike.reports.refresh_window_days', 35));
    }

    /** @return array{ran: bool, days: int} */
    public function refresh(?ReportRange $range = null): array
    {
        $range ??= self::defaultRange();
        $lock = Cache::lock(self::LOCK, 600);
        if (! $lock->get()) {
            return ['ran' => false, 'days' => 0];
        }

        try {
            return ['ran' => true, 'days' => $this->recompute($range)];
        } finally {
            $lock->release();
        }
    }

    private function recompute(ReportRange $range): int
    {
        $rows = DB::select(
            "SELECT DATE(DATE_ADD(o.created_at, INTERVAL 6 HOUR)) AS day,
                    COUNT(*) AS orders_placed,
                    SUM(o.order_status = 'CONFIRMED') AS orders_confirmed,
                    SUM(o.order_status = 'DELIVERED') AS orders_delivered,
                    SUM(o.order_status = 'CANCELLED') AS orders_cancelled,
                    SUM(o.order_status = 'RETURNED') AS orders_returned,
                    COALESCE(SUM(CASE WHEN o.order_status NOT IN ('CANCELLED','RETURNED') THEN o.subtotal END), 0) AS gross_subtotal,
                    COALESCE(SUM(CASE WHEN o.order_status NOT IN ('CANCELLED','RETURNED') THEN COALESCE(o.discount_amount, 0) END), 0) AS total_discount,
                    COALESCE(SUM(CASE WHEN o.order_status NOT IN ('CANCELLED','RETURNED') THEN o.shipping_amount END), 0) AS total_shipping,
                    COALESCE(SUM(CASE WHEN o.order_status = 'DELIVERED' THEN o.total_amount END), 0) AS net_revenue,
                    SUM(o.payment_method = 'BKASH') AS bkash_orders,
                    SUM(o.payment_method = 'COD') AS cod_orders,
                    SUM(o.coupon_id IS NOT NULL) AS coupon_orders
             FROM orders o
             WHERE o.created_at >= ? AND o.created_at < ?
             GROUP BY day",
            [$range->startUtc()->format('Y-m-d H:i:s'), $range->endUtc()->format('Y-m-d H:i:s')],
        );
        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(string) $row->day] = $row;
        }

        // Days with no orders get a zero row, so the trend has no holes and a day that lost its last order is zeroed.
        $now = now()->utc()->format('Y-m-d H:i:s.u');
        $payload = [];
        for ($d = CarbonImmutable::parse($range->from); $d->toDateString() <= $range->to; $d = $d->addDay()) {
            $r = $byDay[$d->toDateString()] ?? null;
            $payload[] = [
                'day' => $d->toDateString(),
                'orders_placed' => (int) ($r->orders_placed ?? 0),
                'orders_confirmed' => (int) ($r->orders_confirmed ?? 0),
                'orders_delivered' => (int) ($r->orders_delivered ?? 0),
                'orders_cancelled' => (int) ($r->orders_cancelled ?? 0),
                'orders_returned' => (int) ($r->orders_returned ?? 0),
                'gross_subtotal' => $r->gross_subtotal ?? '0.00',
                'total_discount' => $r->total_discount ?? '0.00',
                'total_shipping' => $r->total_shipping ?? '0.00',
                'net_revenue' => $r->net_revenue ?? '0.00',
                'bkash_orders' => (int) ($r->bkash_orders ?? 0),
                'cod_orders' => (int) ($r->cod_orders ?? 0),
                'coupon_orders' => (int) ($r->coupon_orders ?? 0),
                'refreshed_at' => $now,
            ];
        }

        DB::transaction(function () use ($payload) {
            foreach (array_chunk($payload, 200) as $chunk) {
                DB::table('report_daily_sales')->upsert(
                    $chunk,
                    ['day'],
                    ['orders_placed', 'orders_confirmed', 'orders_delivered', 'orders_cancelled', 'orders_returned', 'gross_subtotal',
                        'total_discount', 'total_shipping', 'net_revenue', 'bkash_orders', 'cod_orders', 'coupon_orders', 'refreshed_at'],
                );
            }
        });

        return count($payload);
    }
}
