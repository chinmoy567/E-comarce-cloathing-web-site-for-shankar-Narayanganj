<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ShipmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Report assembly and queries (spec 20). Every method is READ-ONLY: one grouped, parameterised SQL statement per
 * figure (no per-row loops, no N+1), with sort keys mapped through the fixed allowlists below so a caller string never
 * reaches SQL. The CSV export calls these same methods, so a download cannot disagree with the screen.
 *
 * Revenue is recognised on orders whose order_status is DELIVERED. Earlier states are pipeline value, CANCELLED is
 * reported separately, and RETURNED is in none of the three. Every amount is orders.total_amount, the server-computed
 * discounted total. Dates bucket orders by created_at (the placed time) on the Asia/Dhaka calendar.
 */
final class ReportService
{
    public const SALES_SORTS = ['unitsSold' => 'units_sold', 'revenue' => 'revenue', 'orderCount' => 'order_count'];

    public const CATEGORY_SORTS = ['revenue' => 'revenue', 'unitsSold' => 'units_sold'];

    public const STOCK_SORTS = ['stockQuantity' => 'v.stock_quantity', 'productName' => 'p.name'];

    public const STOCK_FILTERS = ['all', 'out_of_stock', 'low_stock'];

    public const GRANULARITIES = ['day', 'week', 'month'];

    /** Orders still moving toward delivery: pipeline value, not revenue. */
    private const PIPELINE = "('PENDING_CONFIRMATION','COD_VERIFICATION_PENDING','CONFIRMED','PROCESSING')";

    /** Excluded from discount and shipping totals. */
    private const DEAD = "('CANCELLED','RETURNED')";

    /** @return array{computedAt: string, rollupRefreshedAt: ?string, revenueRecognition: string} */
    public function meta(?string $rollupRefreshedAt = null): array
    {
        return [
            'computedAt' => now()->utc()->toIso8601String(),
            'rollupRefreshedAt' => $rollupRefreshedAt,
            'revenueRecognition' => 'ORDER_STATUS_DELIVERED',
        ];
    }

    /** @return array{maxRangeDays: int, timezone: string} */
    public function config(): array
    {
        return ['maxRangeDays' => ReportRange::maxDays(), 'timezone' => ReportRange::TIMEZONE];
    }

    // ---- Sales ------------------------------------------------------------------------------------------------

    public function salesSummary(ReportRange $r): array
    {
        $row = DB::selectOne(
            "SELECT
               COALESCE(SUM(CASE WHEN o.order_status = 'DELIVERED' THEN o.total_amount END), 0) AS delivered_revenue,
               COALESCE(SUM(CASE WHEN o.order_status IN ".self::PIPELINE." THEN o.total_amount END), 0) AS pipeline_value,
               COALESCE(SUM(CASE WHEN o.order_status = 'CANCELLED' THEN o.total_amount END), 0) AS cancelled_value,
               COALESCE(SUM(CASE WHEN o.order_status = 'DELIVERED' THEN 1 ELSE 0 END), 0) AS orders_delivered,
               COALESCE(SUM(CASE WHEN o.order_status NOT IN ".self::DEAD." THEN COALESCE(o.discount_amount, 0) END), 0) AS total_discount,
               COALESCE(SUM(CASE WHEN o.order_status NOT IN ".self::DEAD." THEN o.shipping_amount END), 0) AS total_shipping
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ?",
            $this->bounds($r),
        );

        $delivered = (float) $row->delivered_revenue;
        $count = (int) $row->orders_delivered;

        return [
            'range' => $r->toArray(),
            'deliveredRevenue' => $this->money($delivered),
            'pipelineValue' => $this->money($row->pipeline_value),
            'cancelledValue' => $this->money($row->cancelled_value),
            'ordersDelivered' => $count,
            'averageOrderValue' => $count === 0 ? 0.0 : $this->money($delivered / $count),
            'totalDiscountGiven' => $this->money($row->total_discount),
            'totalShipping' => $this->money($row->total_shipping),
            'meta' => $this->meta(),
        ];
    }

    /** Reads only the rollup. rollupRefreshedAt is the OLDEST refresh in range, so staleness shows. */
    public function salesTrend(ReportRange $r, string $granularity): array
    {
        $bucket = match ($granularity) {
            'week' => 'DATE_SUB(d.day, INTERVAL WEEKDAY(d.day) DAY)',
            'month' => "DATE_FORMAT(d.day, '%Y-%m-01')",
            default => 'd.day',
        };

        $rows = DB::select(
            "SELECT {$bucket} AS bucket,
                SUM(d.orders_placed) AS orders_placed, SUM(d.orders_confirmed) AS orders_confirmed,
                SUM(d.orders_delivered) AS orders_delivered, SUM(d.orders_cancelled) AS orders_cancelled,
                SUM(d.orders_returned) AS orders_returned, SUM(d.gross_subtotal) AS gross_subtotal,
                SUM(d.total_discount) AS total_discount, SUM(d.total_shipping) AS total_shipping,
                SUM(d.net_revenue) AS net_revenue, SUM(d.bkash_orders) AS bkash_orders, SUM(d.cod_orders) AS cod_orders,
                SUM(d.coupon_orders) AS coupon_orders, MIN(d.refreshed_at) AS refreshed_at
             FROM report_daily_sales d
             WHERE d.day BETWEEN ? AND ?
             GROUP BY bucket ORDER BY bucket",
            [$r->from, $r->to],
        );

        $oldest = null;
        $points = [];
        foreach ($rows as $p) {
            $oldest = $oldest === null || $p->refreshed_at < $oldest ? $p->refreshed_at : $oldest;
            $points[] = [
                'day' => substr((string) $p->bucket, 0, 10),
                'ordersPlaced' => (int) $p->orders_placed,
                'ordersConfirmed' => (int) $p->orders_confirmed,
                'ordersDelivered' => (int) $p->orders_delivered,
                'ordersCancelled' => (int) $p->orders_cancelled,
                'ordersReturned' => (int) $p->orders_returned,
                'grossSubtotal' => $this->money($p->gross_subtotal),
                'totalDiscount' => $this->money($p->total_discount),
                'totalShipping' => $this->money($p->total_shipping),
                'netRevenue' => $this->money($p->net_revenue),
                'bkashOrders' => (int) $p->bkash_orders,
                'codOrders' => (int) $p->cod_orders,
                'couponOrders' => (int) $p->coupon_orders,
            ];
        }

        return [
            'range' => $r->toArray(),
            'granularity' => $granularity,
            'points' => $points,
            'meta' => $this->meta($oldest === null ? null : CarbonImmutable::parse($oldest, 'UTC')->toIso8601String()),
        ];
    }

    /** Units and revenue per product over DELIVERED orders (line_total is pre-coupon; discounts are not allocated to lines). */
    public function salesByProduct(ReportRange $r, string $sort, string $order, int $page, int $pageSize): array
    {
        $from = "FROM order_items oi
            JOIN orders o ON o.id = oi.order_id AND o.order_status = 'DELIVERED'
            JOIN products p ON p.id = oi.product_id
            WHERE o.created_at >= ? AND o.created_at < ?";

        $total = (int) DB::selectOne("SELECT COUNT(DISTINCT p.id) AS total {$from}", $this->bounds($r))->total;
        $rows = DB::select(
            "SELECT p.id AS product_id, p.name AS product_name, SUM(oi.quantity) AS units_sold,
                    SUM(oi.line_total) AS revenue, COUNT(DISTINCT oi.order_id) AS order_count
             {$from}
             GROUP BY p.id, p.name
             ORDER BY ".self::SALES_SORTS[$sort].' '.$this->dir($order).", p.name ASC, p.id ASC
             LIMIT ? OFFSET ?",
            [...$this->bounds($r), $pageSize, ($page - 1) * $pageSize],
        );

        return $this->listReport(array_map(fn ($x) => [
            'productId' => (string) $x->product_id,
            'productName' => (string) $x->product_name,
            'unitsSold' => (int) $x->units_sold,
            'revenue' => $this->money($x->revenue),
            'orderCount' => (int) $x->order_count,
        ], $rows), $total, $page, $pageSize);
    }

    public function salesByCategory(ReportRange $r, string $sort, string $order, int $page, int $pageSize): array
    {
        $from = "FROM order_items oi
            JOIN orders o ON o.id = oi.order_id AND o.order_status = 'DELIVERED'
            JOIN products p ON p.id = oi.product_id
            JOIN categories cat ON cat.id = p.category_id
            WHERE o.created_at >= ? AND o.created_at < ?";

        $total = (int) DB::selectOne("SELECT COUNT(DISTINCT cat.id) AS total {$from}", $this->bounds($r))->total;
        $rows = DB::select(
            "SELECT cat.id AS category_id, cat.name AS category_name, SUM(oi.quantity) AS units_sold, SUM(oi.line_total) AS revenue
             {$from}
             GROUP BY cat.id, cat.name
             ORDER BY ".self::CATEGORY_SORTS[$sort].' '.$this->dir($order).", cat.name ASC, cat.id ASC
             LIMIT ? OFFSET ?",
            [...$this->bounds($r), $pageSize, ($page - 1) * $pageSize],
        );

        return $this->listReport(array_map(fn ($x) => [
            'categoryId' => (string) $x->category_id,
            'categoryName' => (string) $x->category_name,
            'unitsSold' => (int) $x->units_sold,
            'revenue' => $this->money($x->revenue),
        ], $rows), $total, $page, $pageSize);
    }

    // ---- Orders and payments ----------------------------------------------------------------------------------

    public function ordersSummary(ReportRange $r): array
    {
        $b = $this->bounds($r);
        $status = DB::select('SELECT o.order_status AS k, COUNT(*) AS v FROM orders o WHERE o.created_at >= ? AND o.created_at < ? GROUP BY o.order_status', $b);
        $method = DB::select('SELECT o.payment_method AS k, COUNT(*) AS v FROM orders o WHERE o.created_at >= ? AND o.created_at < ? GROUP BY o.payment_method', $b);
        $failed = DB::selectOne(
            "SELECT COUNT(*) AS v FROM shipments sh JOIN orders o ON o.id = sh.order_id
             WHERE o.created_at >= ? AND o.created_at < ? AND sh.shipment_status IN ('CREATION_FAILED','DELIVERY_FAILED')",
            $b,
        );

        return [
            'range' => $r->toArray(),
            'byStatus' => $this->zeroFilled(array_column(OrderStatus::cases(), 'value'), $status),
            'failedShipments' => (int) $failed->v,
            'byPaymentMethod' => $this->zeroFilled(array_column(PaymentMethod::cases(), 'value'), $method),
            'meta' => $this->meta(),
        ];
    }

    public function paymentsSummary(ReportRange $r): array
    {
        $x = DB::selectOne(
            "SELECT
               COALESCE(SUM(o.payment_method = 'BKASH'), 0) AS bkash_orders,
               COALESCE(SUM(o.payment_method = 'COD'), 0) AS cod_orders,
               COALESCE(SUM(o.payment_method = 'BKASH' AND o.payment_status = 'PENDING_VERIFICATION'), 0) AS bkash_pending,
               COALESCE(SUM(o.payment_method = 'BKASH' AND o.payment_status = 'PAID_VERIFIED'), 0) AS bkash_verified,
               COALESCE(SUM(o.payment_method = 'BKASH' AND o.payment_status = 'REJECTED'), 0) AS bkash_rejected,
               COALESCE(SUM(o.payment_method = 'COD' AND o.payment_status = 'PENDING_COLLECTION'), 0) AS cod_pending,
               COALESCE(SUM(o.payment_method = 'COD' AND o.payment_status = 'PAID_COLLECTED'), 0) AS cod_collected,
               COALESCE(SUM(o.payment_method = 'COD' AND o.order_status = 'DELIVERED' AND o.payment_status = 'PENDING_COLLECTION'), 0) AS cod_discrepancy
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ?",
            $this->bounds($r),
        );

        return [
            'range' => $r->toArray(),
            'bkashOrders' => (int) $x->bkash_orders,
            'codOrders' => (int) $x->cod_orders,
            'bkashPendingVerification' => (int) $x->bkash_pending,
            'bkashVerified' => (int) $x->bkash_verified,
            'bkashRejected' => (int) $x->bkash_rejected,
            'codPendingCollection' => (int) $x->cod_pending,
            'codCollected' => (int) $x->cod_collected,
            'codCollectionDiscrepancies' => (int) $x->cod_discrepancy,
            'meta' => $this->meta(),
        ];
    }

    // ---- Products ---------------------------------------------------------------------------------------------

    public function productsPerformance(ReportRange $r, string $sort, string $order, int $page, int $pageSize): array
    {
        return $this->salesByProduct($r, $sort, $order, $page, $pageSize);
    }

    /**
     * Point-in-time stock per variant. Out-of-stock and low-stock are DERIVED from stock_quantity and the variant's own
     * threshold, never stored (05-admin-operations 5.1). `low_stock` means in stock but at or below the threshold.
     */
    public function productsStock(string $filter, string $sort, string $order, int $page, int $pageSize): array
    {
        $where = match ($filter) {
            'out_of_stock' => 'WHERE v.stock_quantity = 0',
            'low_stock' => 'WHERE v.stock_quantity > 0 AND v.stock_quantity <= v.low_stock_threshold',
            default => '',
        };

        $total = (int) DB::selectOne("SELECT COUNT(*) AS total FROM product_variants v {$where}")->total;
        $rows = DB::select(
            "SELECT v.id AS variant_id, v.product_id, p.name AS product_name, v.sku, v.stock_quantity, v.low_stock_threshold,
                    COALESCE((SELECT GROUP_CONCAT(av.value ORDER BY pa.display_order, av.display_order, av.value SEPARATOR ' / ')
                                FROM product_variant_values vv
                                JOIN product_attribute_values av ON av.id = vv.attribute_value_id
                                JOIN product_attributes pa ON pa.id = av.attribute_id
                               WHERE vv.variant_id = v.id), 'Default') AS variant_label,
                    CASE WHEN v.stock_quantity = 0 THEN 'OUT_OF_STOCK'
                         WHEN v.stock_quantity <= v.low_stock_threshold THEN 'LOW_STOCK'
                         ELSE 'IN_STOCK' END AS stock_state
             FROM product_variants v JOIN products p ON p.id = v.product_id
             {$where}
             ORDER BY ".self::STOCK_SORTS[$sort].' '.$this->dir($order).", p.name ASC, v.id ASC
             LIMIT ? OFFSET ?",
            [$pageSize, ($page - 1) * $pageSize],
        );

        return $this->listReport(array_map(fn ($x) => [
            'productId' => (string) $x->product_id,
            'productName' => (string) $x->product_name,
            'variantId' => (string) $x->variant_id,
            'variantLabel' => (string) $x->variant_label,
            'sku' => $x->sku,
            'stockQuantity' => (int) $x->stock_quantity,
            'lowStockThreshold' => $x->low_stock_threshold === null ? null : (int) $x->low_stock_threshold,
            'stockState' => (string) $x->stock_state,
        ], $rows), $total, $page, $pageSize);
    }

    // ---- Customers --------------------------------------------------------------------------------------------

    /** Counts over `customers` rows, so a guest who later claimed an account is counted once. No personal data. */
    public function customersSummary(ReportRange $r): array
    {
        $b = $this->bounds($r);
        $base = DB::selectOne(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(account_type = 'REGISTERED'), 0) AS registered,
                    COALESCE(SUM(account_type = 'GUEST'), 0) AS guests,
                    COALESCE(SUM(created_at >= ? AND created_at < ?), 0) AS new_in_range
             FROM customers",
            $b,
        );
        $orders = DB::selectOne(
            "SELECT COALESCE(SUM(cu.account_type = 'REGISTERED'), 0) AS by_registered,
                    COALESCE(SUM(cu.account_type = 'GUEST'), 0) AS by_guest,
                    COUNT(DISTINCT o.customer_id) AS distinct_customers
             FROM orders o JOIN customers cu ON cu.id = o.customer_id
             WHERE o.created_at >= ? AND o.created_at < ?",
            $b,
        );
        $returning = DB::selectOne('SELECT COUNT(*) AS v FROM (SELECT customer_id FROM orders GROUP BY customer_id HAVING COUNT(*) >= 2) t');

        $orderTotal = (int) $orders->by_registered + (int) $orders->by_guest;
        $distinct = (int) $orders->distinct_customers;

        return [
            'range' => $r->toArray(),
            'totalCustomers' => (int) $base->total,
            'registeredCustomers' => (int) $base->registered,
            'guestReferences' => (int) $base->guests,
            'newCustomersInRange' => (int) $base->new_in_range,
            'returningCustomers' => (int) $returning->v,
            'ordersByRegistered' => (int) $orders->by_registered,
            'ordersByGuest' => (int) $orders->by_guest,
            'averageOrdersPerCustomer' => $distinct === 0 ? 0.0 : round($orderTotal / $distinct, 2),
            'meta' => $this->meta(),
        ];
    }

    // ---- Shipments --------------------------------------------------------------------------------------------

    /** Courier rows come from the `couriers` registry (LEFT JOIN), so a newly added courier appears with no code change. */
    public function shipmentsSummary(ReportRange $r): array
    {
        $b = $this->bounds($r);
        $couriers = DB::select(
            "SELECT cr.code, cr.name, COUNT(sh.id) AS total,
                    COALESCE(SUM(sh.shipment_status = 'DELIVERED'), 0) AS delivered,
                    COALESCE(SUM(sh.shipment_status = 'DELIVERY_FAILED'), 0) AS failed_delivery,
                    COALESCE(SUM(sh.shipment_status = 'RETURNED'), 0) AS returned,
                    COALESCE(SUM(sh.shipment_status = 'CREATION_FAILED'), 0) AS creation_failed
             FROM couriers cr
             LEFT JOIN (SELECT s.id, s.courier, s.shipment_status FROM shipments s JOIN orders o ON o.id = s.order_id
                         WHERE o.created_at >= ? AND o.created_at < ?) sh ON sh.courier = cr.code
             GROUP BY cr.code, cr.name, cr.display_order
             ORDER BY cr.display_order, cr.code",
            $b,
        );
        $statuses = DB::select(
            'SELECT s.shipment_status AS k, COUNT(*) AS v FROM shipments s JOIN orders o ON o.id = s.order_id
             WHERE o.created_at >= ? AND o.created_at < ? GROUP BY s.shipment_status',
            $b,
        );

        return [
            'range' => $r->toArray(),
            'byCourier' => array_map(function ($c) {
                $delivered = (int) $c->delivered;
                $failed = (int) $c->failed_delivery;
                $returned = (int) $c->returned;
                $attempted = $delivered + $failed + $returned;

                return [
                    'courierCode' => (string) $c->code,
                    'courierName' => (string) $c->name,
                    'total' => (int) $c->total,
                    'delivered' => $delivered,
                    'failedDelivery' => $failed,
                    'returned' => $returned,
                    'creationFailed' => (int) $c->creation_failed,
                    // null (not 0%) when nothing has been attempted: there is no rate to report.
                    'deliverySuccessRatePercent' => $attempted === 0 ? null : round($delivered / $attempted * 100, 2),
                ];
            }, $couriers),
            'byStatus' => $this->zeroFilled(array_column(ShipmentStatus::cases(), 'value'), $statuses),
            'meta' => $this->meta(),
        ];
    }

    // ---- Coupons ----------------------------------------------------------------------------------------------

    /**
     * Aggregates only: distinctCustomers is a count, never an identity (10-coupon §8.30, 05-admin §5.7). usageCount counts
     * every usage (it is what consumes the limit); totalDiscount excludes cancelled and returned orders so the per-coupon
     * figures add up to totalDiscountGiven.
     */
    public function couponsSummary(ReportRange $r): array
    {
        $b = $this->bounds($r);
        $t = DB::selectOne(
            'SELECT COALESCE(SUM(CASE WHEN o.coupon_id IS NOT NULL AND o.order_status NOT IN '.self::DEAD.' THEN COALESCE(o.discount_amount, 0) END), 0) AS discount,
                    COALESCE(SUM(o.coupon_id IS NOT NULL), 0) AS with_coupon,
                    COALESCE(SUM(o.coupon_id IS NULL), 0) AS without_coupon
             FROM orders o WHERE o.created_at >= ? AND o.created_at < ?',
            $b,
        );
        $top = DB::select(
            'SELECT cp.id AS coupon_id, cp.code, cp.usage_limit, COUNT(cu.id) AS usage_count,
                    COALESCE(SUM(CASE WHEN o.order_status NOT IN '.self::DEAD.' THEN cu.discount_amount END), 0) AS total_discount,
                    COUNT(DISTINCT cu.customer_id) AS distinct_customers
             FROM coupon_usages cu
             JOIN coupons cp ON cp.id = cu.coupon_id
             JOIN orders o ON o.id = cu.order_id
             WHERE o.created_at >= ? AND o.created_at < ?
             GROUP BY cp.id, cp.code, cp.usage_limit
             ORDER BY COUNT(cu.id) DESC, cp.code ASC
             LIMIT ?',
            [...$b, (int) config('frabrilike.reports.top_coupons_limit', 20)],
        );

        return [
            'range' => $r->toArray(),
            'totalDiscountGiven' => $this->money($t->discount),
            'ordersWithCoupon' => (int) $t->with_coupon,
            'ordersWithoutCoupon' => (int) $t->without_coupon,
            'topCoupons' => array_map(fn ($c) => [
                'couponId' => (string) $c->coupon_id,
                'code' => (string) $c->code,
                'usageCount' => (int) $c->usage_count,
                'usageLimit' => $c->usage_limit === null ? null : (int) $c->usage_limit,
                'totalDiscount' => $this->money($c->total_discount),
                'distinctCustomers' => (int) $c->distinct_customers,
            ], $top),
            'meta' => $this->meta(),
        ];
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** A paginator over one already-sliced page, for the Blade pages. */
    public function paginator(array $report, ?string $pageName = 'page'): LengthAwarePaginator
    {
        $p = $report['pagination'];

        return new LengthAwarePaginator($report['data'], $p['total'], $p['pageSize'], $p['page'], ['path' => request()->url(), 'pageName' => $pageName]);
    }

    /** @return array{0: string, 1: string} the UTC [start, end) of the range, bound as parameters */
    private function bounds(ReportRange $r): array
    {
        return [$r->startUtc()->format('Y-m-d H:i:s'), $r->endUtc()->format('Y-m-d H:i:s')];
    }

    private function money(mixed $v): float
    {
        return round((float) $v, 2);
    }

    private function dir(string $order): string
    {
        return $order === 'asc' ? 'ASC' : 'DESC';
    }

    /**
     * @param  list<string>  $keys
     * @param  list<object>  $rows  objects with k and v
     * @return array<string, int>
     */
    private function zeroFilled(array $keys, array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row->k] = (int) $row->v;
        }

        return collect($keys)->mapWithKeys(fn (string $k) => [$k => $counts[$k] ?? 0])->all();
    }

    /** @return array{data: list<array<string, mixed>>, pagination: array<string, int>, meta: array<string, mixed>} */
    private function listReport(array $rows, int $total, int $page, int $pageSize): array
    {
        return [
            'data' => array_values($rows),
            'pagination' => ['page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'totalPages' => max(1, (int) ceil($total / $pageSize))],
            'meta' => $this->meta(),
        ];
    }
}
