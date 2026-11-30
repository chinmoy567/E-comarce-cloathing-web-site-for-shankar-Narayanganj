<?php

use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrderStateHelpers;
use Tests\Support\ReportFixture;
use Tests\Support\StaffHelpers;

/*
| Spec 20: the report figures, the bounded and validated query contract, the analytics.view matrix, the no-PII key set and
| the no-writes guarantee. Ported from backend/tests/spec-20-analytics-reports/reports.api.test.ts. The fixture is
| documented in tests/Support/ReportFixture.php.
*/

uses(RefreshDatabase::class, StaffHelpers::class, OrderStateHelpers::class);

const REPORT_RANGE = 'from=2026-06-02&to=2026-06-30';

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->asStaff($this->admin);
    $this->f = ReportFixture::seed();
});

function reportGet(string $path): Illuminate\Testing\TestResponse
{
    return test()->getJson('/admin/reports'.$path);
}

function reportData(string $path): array
{
    $res = reportGet($path)->assertOk();

    return $res->json('data');
}

describe('sales and revenue recognition (5.9)', function () {
    it('reports delivered revenue, pipeline, cancelled, AOV, discount and shipping separately (acceptance 1, 4, 5, 6)', function () {
        $d = reportData('/sales/summary?'.REPORT_RANGE);

        expect($d)->toMatchArray(['range' => ['from' => '2026-06-02', 'to' => '2026-06-30'], 'ordersDelivered' => 3])
            ->and($d['deliveredRevenue'])->toEqual(3600)   // O1 (discounted 1000, never the 1040 subtotal) + O2 + O8
            ->and($d['pipelineValue'])->toEqual(1150)      // O3 + O4 + O5 + O9
            ->and($d['cancelledValue'])->toEqual(700)      // O6 only: RETURNED (O7) is in none of the three
            ->and($d['averageOrderValue'])->toEqual(1200)
            ->and($d['totalDiscountGiven'])->toEqual(100)
            ->and($d['totalShipping'])->toEqual(60)
            ->and($d['meta'])->toMatchArray(['revenueRecognition' => 'ORDER_STATUS_DELIVERED', 'rollupRefreshedAt' => null])
            ->and($d['meta']['computedAt'])->toBeString();
    });

    it('matches a direct SQL sum over DELIVERED orders (acceptance 4)', function () {
        $direct = (float) DB::table('orders')->where('order_status', 'DELIVERED')
            ->where('created_at', '>=', '2026-06-01 18:00:00')->where('created_at', '<', '2026-06-30 18:00:00')->sum('total_amount');

        expect(reportData('/sales/summary?'.REPORT_RANGE)['deliveredRevenue'])->toEqual($direct);
    });

    it('lands a %s order in exactly one bucket', function (string $status, string $bucket) {
        $this->f->order('ISO', 'reg', 'COD', $status, 'PENDING_COLLECTION', total: 777, at: '2026-07-01 10:00:00');

        $d = reportData('/sales/summary?from=2026-07-01&to=2026-07-01');

        expect([$d['deliveredRevenue'], $d['pipelineValue'], $d['cancelledValue']])->toEqual([
            $bucket === 'revenue' ? 777 : 0,
            $bucket === 'pipeline' ? 777 : 0,
            $bucket === 'cancelled' ? 777 : 0,
        ]);
    })->with([
        ['PENDING_CONFIRMATION', 'pipeline'],
        ['COD_VERIFICATION_PENDING', 'pipeline'],
        ['CONFIRMED', 'pipeline'],
        ['PROCESSING', 'pipeline'],
        ['DELIVERED', 'revenue'],
        ['CANCELLED', 'cancelled'],
        ['RETURNED', 'none'],
    ]);

    it('buckets days on the Asia/Dhaka calendar, not UTC', function () {
        // 17:30Z on 31 May is 23:30 on 31 May in Dhaka; 18:30Z is 00:30 on 1 June.
        expect(reportData('/sales/summary?from=2026-05-31&to=2026-05-31')['deliveredRevenue'])->toEqual(9999)
            ->and(reportData('/sales/summary?from=2026-06-01&to=2026-06-01')['deliveredRevenue'])->toEqual(50);
    });

    it('sales-by-product counts DELIVERED orders only, is sortable and paginated (acceptance 13)', function () {
        $res = reportGet('/sales/by-product?'.REPORT_RANGE)->assertOk();

        expect($res->json('data'))->toEqual([
            ['productId' => $this->f->ids['productA'], 'productName' => 'Shirt A', 'unitsSold' => 3, 'revenue' => 1700, 'orderCount' => 2],
            ['productId' => $this->f->ids['productB'], 'productName' => 'Pant B', 'unitsSold' => 1, 'revenue' => 2000, 'orderCount' => 1],
        ])->and($res->json('pagination'))->toBe(['page' => 1, 'pageSize' => 20, 'total' => 2, 'totalPages' => 1]);

        expect(reportGet('/sales/by-product?'.REPORT_RANGE.'&sort=revenue&order=desc')->json('data.0.productName'))->toBe('Pant B');

        $paged = reportGet('/sales/by-product?'.REPORT_RANGE.'&pageSize=1&page=2')->assertOk();
        expect($paged->json('data'))->toHaveCount(1)
            ->and($paged->json('pagination'))->toBe(['page' => 2, 'pageSize' => 1, 'total' => 2, 'totalPages' => 2]);
    });

    it('sales-by-category groups by the product category', function () {
        expect(reportGet('/sales/by-category?'.REPORT_RANGE)->json('data'))->toEqual([
            ['categoryId' => $this->f->ids['catB'], 'categoryName' => 'Pants', 'unitsSold' => 1, 'revenue' => 2000],
            ['categoryId' => $this->f->ids['catA'], 'categoryName' => 'Shirts', 'unitsSold' => 3, 'revenue' => 1700],
        ]);
    });
});

describe('orders and payments (5.9, 5.21)', function () {
    it('returns a count for every one of the seven order statuses, using the exact enum keys (acceptance 7)', function () {
        $d = reportData('/orders/summary?'.REPORT_RANGE);

        expect(array_keys($d['byStatus']))->toBe(['PENDING_CONFIRMATION', 'COD_VERIFICATION_PENDING', 'CONFIRMED', 'PROCESSING', 'DELIVERED', 'CANCELLED', 'RETURNED'])
            ->and($d['byStatus'])->toBe(['PENDING_CONFIRMATION' => 1, 'COD_VERIFICATION_PENDING' => 1, 'CONFIRMED' => 1, 'PROCESSING' => 1, 'DELIVERED' => 3, 'CANCELLED' => 1, 'RETURNED' => 1])
            ->and($d['failedShipments'])->toBe(2)
            ->and($d['byPaymentMethod'])->toBe(['BKASH' => 3, 'COD' => 6]);
    });

    it('zero-fills statuses with no orders', function () {
        $d = reportData('/orders/summary?from=2026-08-01&to=2026-08-01');

        expect(array_sum($d['byStatus']))->toBe(0)->and($d['byStatus'])->toHaveCount(7)
            ->and($d['byPaymentMethod'])->toBe(['BKASH' => 0, 'COD' => 0]);
    });

    it('returns every payments line 5.9 lists and computes the COD discrepancy (acceptance 8)', function () {
        $d = reportData('/payments/summary?'.REPORT_RANGE);

        expect(collect($d)->except(['range', 'meta'])->all())->toBe([
            'bkashOrders' => 3, 'codOrders' => 6, 'bkashPendingVerification' => 1, 'bkashVerified' => 1, 'bkashRejected' => 1,
            'codPendingCollection' => 5, 'codCollected' => 1, 'codCollectionDiscrepancies' => 1,
        ]);
    });

    it('stores no COD discrepancy flag anywhere (it is computed from the two status fields)', function () {
        $columns = DB::select("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ('orders','payments') AND column_name REGEXP 'discrepan'");

        expect($columns)->toBe([]);
    });
});

describe('stock (5.1: derived, never stored)', function () {
    it('lists exactly the out-of-stock variants (acceptance 11)', function () {
        $res = reportGet('/products/stock?filter=out_of_stock')->assertOk();

        expect(array_column($res->json('data'), 'sku'))->toBe(['A-OUT'])
            ->and($res->json('data.0'))->toMatchArray(['stockQuantity' => 0, 'stockState' => 'OUT_OF_STOCK', 'variantLabel' => 'Default']);
    });

    it("respects each variant's own low-stock threshold (acceptance 12)", function () {
        // B-LOW: 3 <= 5. A-OK also has 3 in stock but a threshold of 2, so it is not low.
        expect(array_column(reportGet('/products/stock?filter=low_stock')->json('data'), 'sku'))->toBe(['B-LOW']);

        $all = reportGet('/products/stock?filter=all&sort=productName&order=asc')->json('data');
        expect(array_column($all, 'stockState', 'sku'))->toEqual(['A-OUT' => 'OUT_OF_STOCK', 'A-OK' => 'IN_STOCK', 'B-LOW' => 'LOW_STOCK', 'B-PLENTY' => 'IN_STOCK']);
    });

    it('stores no stock-state flag anywhere', function () {
        $columns = DB::select("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ('product_variants','products') AND column_name REGEXP 'out_of_stock|low_stock_flag|stock_state'");

        expect($columns)->toBe([]);
    });

    it('products/performance shares the by-product figures', function () {
        expect(reportGet('/products/performance?'.REPORT_RANGE)->json('data.0'))->toMatchArray(['productName' => 'Shirt A', 'unitsSold' => 3]);
    });
});

describe('customers (5.9, 5.7)', function () {
    it('counts registered and guest references, the order share, new and returning customers (acceptance 9)', function () {
        expect(collect(reportData('/customers/summary?'.REPORT_RANGE))->except(['range', 'meta'])->all())->toEqual([
            'totalCustomers' => 3, 'registeredCustomers' => 1, 'guestReferences' => 2, 'newCustomersInRange' => 2,
            'returningCustomers' => 3, 'ordersByRegistered' => 4, 'ordersByGuest' => 5, 'averageOrdersPerCustomer' => 3,
        ]);
    });

    it('counts a guest who later claimed an account once, not twice (acceptance 10)', function () {
        DB::table('customers')->where('id', $this->f->ids['guest1'])->update(['account_type' => 'REGISTERED']);

        $d = reportData('/customers/summary?'.REPORT_RANGE);

        expect([$d['totalCustomers'], $d['registeredCustomers'], $d['guestReferences']])->toBe([3, 2, 1]);
    });
});

describe('shipments (4.9: registry-driven)', function () {
    it('groups by courier from the registry, so a newly added courier appears with no code change (acceptance 14)', function () {
        $d = reportData('/shipments/summary?'.REPORT_RANGE);
        $byCode = array_column($d['byCourier'], null, 'courierCode');

        expect($byCode['PATHAO'])->toMatchArray(['total' => 2, 'delivered' => 1, 'returned' => 1, 'failedDelivery' => 0])
            ->and($byCode['PATHAO']['deliverySuccessRatePercent'])->toEqual(50)
            ->and($byCode['STEADFAST'])->toMatchArray(['total' => 2, 'delivered' => 0, 'failedDelivery' => 1, 'creationFailed' => 1])
            ->and($byCode['STEADFAST']['deliverySuccessRatePercent'])->toEqual(0)
            // TESTEX is in the registry only: no shipments, so its rate is null (not 0%).
            ->and($byCode['TESTEX'])->toMatchArray(['courierName' => 'Test Express', 'total' => 0, 'deliverySuccessRatePercent' => null])
            ->and($d['byStatus'])->toHaveCount(10)
            ->and($d['byStatus'])->toMatchArray(['DELIVERED' => 1, 'RETURNED' => 1, 'DELIVERY_FAILED' => 1, 'CREATION_FAILED' => 1, 'NOT_CREATED' => 0]);
    });
});

describe('coupons (5.9, 8.29, 8.30)', function () {
    it('reports discount given, coupon vs non-coupon orders, and usage against the limit (acceptance 15)', function () {
        $d = reportData('/coupons/summary?'.REPORT_RANGE);

        expect($d)->toMatchArray(['ordersWithCoupon' => 1, 'ordersWithoutCoupon' => 8])
            ->and($d['totalDiscountGiven'])->toEqual(100)
            ->and($d['topCoupons'])->toEqual([
                ['couponId' => $this->f->ids['coupon'], 'code' => 'SAVE100', 'usageCount' => 1, 'usageLimit' => 100, 'totalDiscount' => 100, 'distinctCustomers' => 1],
            ]);
    });

    it('counts a usage on a cancelled order toward the limit but not toward discount given', function () {
        $id = $this->f->order('CXL', 'reg', 'COD', 'CANCELLED', 'PENDING_COLLECTION', total: 450, at: '2026-06-20 10:00:00', subtotal: 500, discount: 50, coupon: true);
        DB::table('coupon_usages')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'coupon_id' => $this->f->ids['coupon'], 'order_id' => $id, 'customer_id' => $this->f->ids['reg'], 'discount_amount' => '50.00']);

        $d = reportData('/coupons/summary?'.REPORT_RANGE);

        expect($d['totalDiscountGiven'])->toEqual(100)
            ->and($d['topCoupons'][0])->toMatchArray(['usageCount' => 2])
            ->and(array_sum(array_column($d['topCoupons'], 'totalDiscount')))->toEqual($d['totalDiscountGiven']);
    });
});

describe('bounded, validated queries (11.4, 11.6)', function () {
    $ranged = ['/sales/summary', '/sales/trend', '/sales/by-product', '/sales/by-category', '/orders/summary', '/payments/summary', '/products/performance', '/customers/summary', '/shipments/summary', '/coupons/summary'];

    it('requires from and to on every ranged report (acceptance 3)', function (string $path) {
        reportGet($path)->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        reportGet($path.'?from=2026-06-02')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        reportGet($path.'?to=2026-06-30')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
    })->with($ranged);

    it('rejects a range over the cap with RANGE_TOO_LARGE, and accepts exactly the cap', function () {
        reportGet('/sales/summary?from=2025-01-01&to=2026-06-30')->assertStatus(400)->assertJsonPath('error.code', 'RANGE_TOO_LARGE');
        reportGet('/sales/summary?from=2025-06-30&to=2026-06-30')->assertOk(); // 366 days inclusive
        reportGet('/sales/summary?from=2025-06-29&to=2026-06-30')->assertStatus(400)->assertJsonPath('error.code', 'RANGE_TOO_LARGE');
    });

    it('rejects from after to, malformed dates and unknown parameters', function () {
        reportGet('/sales/summary?from=2026-06-30&to=2026-06-02')->assertStatus(400)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        reportGet('/sales/summary?from=2026-02-30&to=2026-03-01')->assertStatus(400);
        reportGet('/sales/summary?from=06/02/2026&to=2026-06-30')->assertStatus(400);
        reportGet('/sales/summary?'.REPORT_RANGE.'&extra=1')->assertStatus(400);
    });

    it('rejects an arbitrary sort field instead of reaching SQL (acceptance 22)', function () {
        reportGet('/sales/by-product?'.REPORT_RANGE.'&sort=name')->assertStatus(400);
        reportGet('/sales/by-product?'.REPORT_RANGE.'&sort=revenue;DROP TABLE orders')->assertStatus(400);
        reportGet('/sales/by-product?'.REPORT_RANGE.'&order=sideways')->assertStatus(400);
        reportGet('/sales/by-category?'.REPORT_RANGE.'&sort=orderCount')->assertStatus(400);
        reportGet('/products/stock?sort=unitsSold')->assertStatus(400);
        reportGet('/products/stock?filter=everything')->assertStatus(400);
        expect(DB::table('orders')->count())->toBeGreaterThan(0);
    });

    it('bounds the page size on every list-shaped report (acceptance 13)', function (string $path) {
        reportGet($path.'&pageSize=101')->assertStatus(400);
        reportGet($path.'&pageSize=0')->assertStatus(400);
        reportGet($path.'&page=0')->assertStatus(400);
        expect(reportGet($path.'&pageSize=100')->assertOk()->json('pagination.pageSize'))->toBe(100);
    })->with(['/sales/by-product?'.REPORT_RANGE, '/sales/by-category?'.REPORT_RANGE, '/products/performance?'.REPORT_RANGE, '/products/stock?filter=all']);

    it('exposes the cap and timezone through /config', function () {
        expect(reportData('/config'))->toBe(['maxRangeDays' => 366, 'timezone' => 'Asia/Dhaka']);
    });

    it('marks every report response no-store (financial data)', function () {
        expect(reportGet('/sales/summary?'.REPORT_RANGE)->headers->get('Cache-Control'))->toContain('no-store');
    });
});

describe('analytics.view enforcement (5.18, 5.9)', function () {
    $endpoints = [
        '/config', '/sales/summary?'.REPORT_RANGE, '/sales/trend?'.REPORT_RANGE, '/sales/by-product?'.REPORT_RANGE, '/sales/by-category?'.REPORT_RANGE,
        '/orders/summary?'.REPORT_RANGE, '/payments/summary?'.REPORT_RANGE, '/products/performance?'.REPORT_RANGE, '/products/stock',
        '/customers/summary?'.REPORT_RANGE, '/shipments/summary?'.REPORT_RANGE, '/coupons/summary?'.REPORT_RANGE,
    ];

    it('requires authentication on every report endpoint (401)', function () use ($endpoints) {
        auth('admin')->logout();
        $this->app['auth']->forgetGuards();
        foreach ($endpoints as $path) {
            $this->getJson('/admin/reports'.$path)->assertUnauthorized();
        }
    });

    it('an ungranted Manager gets 403 on every endpoint; the grant makes them 200; revoking restores 403 (acceptance 2)', function () use ($endpoints) {
        $manager = $this->makeManager(['must_change_password' => false]);
        $permissions = app(PermissionService::class);

        $this->forgetGuards();
        $this->asStaff($manager);
        foreach ($endpoints as $path) {
            $this->getJson('/admin/reports'.$path)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        }
        $this->postJson('/admin/reports/exports', ['report' => 'sales-summary', 'from' => '2026-06-02', 'to' => '2026-06-30'])->assertForbidden();

        $permissions->grant($manager->id, 'analytics.view', $this->admin->id);
        foreach ($endpoints as $path) {
            $this->getJson('/admin/reports'.$path)->assertOk();
        }

        $permissions->revoke($manager->id, 'analytics.view');
        foreach ($endpoints as $path) {
            $this->getJson('/admin/reports'.$path)->assertForbidden();
        }
    });

    it('keeps dashboard.view separate: a Manager can still read the dashboard counters without analytics.view', function () {
        $manager = $this->managerWith('dashboard.view');
        $this->forgetGuards();
        $this->asStaff($manager);

        $this->getJson('/admin/dashboard/summary')->assertOk();
        $this->getJson('/admin/reports/sales/summary?'.REPORT_RANGE)->assertForbidden();
    });
});

describe('no personal data in any report (8.30, 5.7)', function () {
    /** Every key a report may return. A new field fails this test until it is reviewed and added here. */
    $allowed = [
        'data', 'pagination', 'page', 'pageSize', 'total', 'totalPages', 'meta', 'computedAt', 'rollupRefreshedAt', 'revenueRecognition',
        'range', 'from', 'to', 'granularity', 'points', 'day', 'maxRangeDays', 'timezone',
        'deliveredRevenue', 'pipelineValue', 'cancelledValue', 'ordersDelivered', 'averageOrderValue', 'totalDiscountGiven', 'totalShipping',
        'ordersPlaced', 'ordersConfirmed', 'ordersCancelled', 'ordersReturned', 'grossSubtotal', 'totalDiscount', 'netRevenue', 'bkashOrders', 'codOrders', 'couponOrders',
        'productId', 'productName', 'unitsSold', 'revenue', 'orderCount', 'categoryId', 'categoryName',
        'byStatus', 'failedShipments', 'byPaymentMethod', 'BKASH', 'COD',
        'PENDING_CONFIRMATION', 'COD_VERIFICATION_PENDING', 'CONFIRMED', 'PROCESSING', 'DELIVERED', 'CANCELLED', 'RETURNED',
        'bkashPendingVerification', 'bkashVerified', 'bkashRejected', 'codPendingCollection', 'codCollected', 'codCollectionDiscrepancies',
        'variantId', 'variantLabel', 'sku', 'stockQuantity', 'lowStockThreshold', 'stockState',
        'totalCustomers', 'registeredCustomers', 'guestReferences', 'newCustomersInRange', 'returningCustomers', 'ordersByRegistered', 'ordersByGuest', 'averageOrdersPerCustomer',
        'byCourier', 'courierCode', 'courierName', 'delivered', 'failedDelivery', 'returned', 'creationFailed', 'deliverySuccessRatePercent',
        'NOT_CREATED', 'CREATING', 'CREATED', 'SHIPPED', 'IN_TRANSIT', 'OUT_FOR_DELIVERY', 'CREATION_FAILED', 'DELIVERY_FAILED',
        'ordersWithCoupon', 'ordersWithoutCoupon', 'topCoupons', 'couponId', 'code', 'usageCount', 'usageLimit', 'distinctCustomers',
    ];

    it('uses only reviewed keys and no customer contact, payment or risk field (acceptance 16, 17)', function () use ($allowed) {
        $keysOf = function ($value, array &$out = []) use (&$keysOf) {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    if (is_string($k)) {
                        $out[$k] = true;
                    }
                    $keysOf($v, $out);
                }
            }

            return $out;
        };

        foreach ([
            '/sales/summary?'.REPORT_RANGE, '/sales/trend?'.REPORT_RANGE, '/sales/by-product?'.REPORT_RANGE, '/sales/by-category?'.REPORT_RANGE, '/orders/summary?'.REPORT_RANGE,
            '/payments/summary?'.REPORT_RANGE, '/products/performance?'.REPORT_RANGE, '/products/stock', '/customers/summary?'.REPORT_RANGE, '/shipments/summary?'.REPORT_RANGE,
            '/coupons/summary?'.REPORT_RANGE, '/config',
        ] as $url) {
            $body = reportGet($url)->assertOk()->json();
            $keys = array_keys($keysOf($body));

            expect(array_values(array_filter($keys, fn ($k) => preg_match('/full_?name|phone|email|address|transaction|proof|risk|customer_?id|password|note/i', $k))))->toBe([], $url)
                ->and(array_values(array_diff($keys, $allowed)))->toBe([], "unreviewed key in {$url}");

            $text = json_encode($body);
            foreach (['Reg Customer', 'Guest One', 'Guest Two', '01711000001', '01711111111', 'Order Tester'] as $secret) {
                expect($text)->not->toContain($secret);
            }
        }
    });
});

describe('reports perform no writes (acceptance 23)', function () {
    it('leaves every business table byte-identical after the full report suite', function () {
        $tables = ['orders', 'order_items', 'customers', 'products', 'product_variants', 'categories', 'coupons', 'coupon_usages', 'shipments', 'couriers', 'order_status_history', 'audit_logs', 'users', 'user_permissions'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($t) => [$t => [DB::table($t)->count(), DB::selectOne("CHECKSUM TABLE `{$t}`")->Checksum]])->all();

        $before = $snapshot();
        foreach ([
            '/sales/summary?'.REPORT_RANGE, '/sales/trend?'.REPORT_RANGE, '/sales/by-product?'.REPORT_RANGE, '/sales/by-category?'.REPORT_RANGE, '/orders/summary?'.REPORT_RANGE,
            '/payments/summary?'.REPORT_RANGE, '/products/performance?'.REPORT_RANGE, '/products/stock?filter=low_stock', '/customers/summary?'.REPORT_RANGE,
            '/shipments/summary?'.REPORT_RANGE, '/coupons/summary?'.REPORT_RANGE, '/config',
        ] as $url) {
            reportGet($url)->assertOk();
        }

        expect($snapshot())->toBe($before);
    });
});
