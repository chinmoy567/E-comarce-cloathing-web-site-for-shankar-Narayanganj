<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The seeded data every spec 20 report test reads (ported from the legacy fixture). All in the range
 * 2026-06-02..2026-06-30, Asia/Dhaka:
 *
 *   O1 DELIVERED  COD   PAID_COLLECTED       1000 (coupon, discount 100, shipping 60, subtotal 1040)  registered
 *   O2 DELIVERED  BKASH PAID_VERIFIED        2000                                                      guest1
 *   O3 PENDING_CONFIRMATION BKASH PENDING_VERIFICATION 500                                              guest2
 *   O4 CONFIRMED  COD   PENDING_COLLECTION    300                                                      registered
 *   O5 PROCESSING COD   PENDING_COLLECTION    200                                                      guest1
 *   O6 CANCELLED  BKASH REJECTED              700                                                      registered
 *   O7 RETURNED   COD   PENDING_COLLECTION    400                                                      guest2
 *   O8 DELIVERED  COD   PENDING_COLLECTION    600 (collection discrepancy)                              guest1
 *   O9 COD_VERIFICATION_PENDING COD PENDING_COLLECTION 150                                              registered
 * Outside the range: O10 DELIVERED 9999 at 23:30 on 31 May Dhaka; O11 DELIVERED 50 at 00:30 on 1 Jun Dhaka (guest2).
 */
final class ReportFixture
{
    public const RANGE = ['from' => '2026-06-02', 'to' => '2026-06-30'];

    /** @var array<string, string> */
    public array $ids = [];

    /** @var array<string, string> order key => order id */
    public array $orders = [];

    public static function seed(): self
    {
        $f = new self;

        $f->ids['reg'] = Customer::factory()->registered()->create(['full_name' => 'Reg Customer', 'phone_number' => '01711000001', 'created_at' => '2026-06-05 10:00:00'])->id;
        $f->ids['guest1'] = Customer::factory()->create(['full_name' => 'Guest One', 'phone_number' => '01711000002', 'created_at' => '2026-06-06 10:00:00'])->id;
        $f->ids['guest2'] = Customer::factory()->create(['full_name' => 'Guest Two', 'phone_number' => '01711000003', 'created_at' => '2026-05-20 10:00:00'])->id;

        $f->ids['catA'] = Category::factory()->create(['name' => 'Shirts'])->id;
        $f->ids['catB'] = Category::factory()->create(['name' => 'Pants'])->id;
        $f->ids['productA'] = Product::factory()->create(['name' => 'Shirt A', 'category_id' => $f->ids['catA']])->id;
        $f->ids['productB'] = Product::factory()->create(['name' => 'Pant B', 'category_id' => $f->ids['catB']])->id;

        $variant = fn (string $product, string $sku, int $stock, int $threshold) => ProductVariant::factory()->create([
            'product_id' => $f->ids[$product], 'sku' => $sku, 'stock_quantity' => $stock, 'low_stock_threshold' => $threshold,
        ])->id;
        $f->ids['variantA'] = $variant('productA', 'A-OUT', 0, 5);     // OUT_OF_STOCK
        $f->ids['variantB'] = $variant('productB', 'B-LOW', 3, 5);     // LOW_STOCK (3 <= 5)
        $f->ids['variantC'] = $variant('productA', 'A-OK', 3, 2);      // IN_STOCK: same stock as B but its own threshold is 2
        $f->ids['variantD'] = $variant('productB', 'B-PLENTY', 100, 5); // IN_STOCK

        $f->ids['coupon'] = (string) Str::uuid();
        DB::table('coupons')->insert([
            'id' => $f->ids['coupon'], 'code' => 'SAVE100', 'name' => 'Save 100', 'discount_type' => 'FIXED_AMOUNT', 'discount_value' => '100.00',
            'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00', 'usage_limit' => 100, 'usage_count' => 1, 'status' => 'ACTIVE',
        ]);

        $at = fn (int $d) => sprintf('2026-06-%02d 10:00:00', $d);
        $f->order('O1', 'reg', 'COD', 'DELIVERED', 'PAID_COLLECTED', total: 1000, at: $at(10), subtotal: 1040, shipping: 60, discount: 100, coupon: true, qty: 2, line: 1100);
        $f->order('O2', 'guest1', 'BKASH', 'DELIVERED', 'PAID_VERIFIED', total: 2000, at: $at(11), product: 'productB', qty: 1, line: 2000);
        $f->order('O3', 'guest2', 'BKASH', 'PENDING_CONFIRMATION', 'PENDING_VERIFICATION', total: 500, at: $at(12), qty: 5);
        $f->order('O4', 'reg', 'COD', 'CONFIRMED', 'PENDING_COLLECTION', total: 300, at: $at(13));
        $f->order('O5', 'guest1', 'COD', 'PROCESSING', 'PENDING_COLLECTION', total: 200, at: $at(14));
        $f->order('O6', 'reg', 'BKASH', 'CANCELLED', 'REJECTED', total: 700, at: $at(15));
        $f->order('O7', 'guest2', 'COD', 'RETURNED', 'PENDING_COLLECTION', total: 400, at: $at(16));
        $f->order('O8', 'guest1', 'COD', 'DELIVERED', 'PENDING_COLLECTION', total: 600, at: $at(17), qty: 1, line: 600);
        $f->order('O9', 'reg', 'COD', 'COD_VERIFICATION_PENDING', 'PENDING_COLLECTION', total: 150, at: $at(18));
        $f->order('O10', 'guest2', 'COD', 'DELIVERED', 'PAID_COLLECTED', total: 9999, at: '2026-05-31 17:30:00');
        $f->order('O11', 'guest2', 'COD', 'DELIVERED', 'PAID_COLLECTED', total: 50, at: '2026-05-31 18:30:00');

        DB::table('coupon_usages')->insert([
            'id' => (string) Str::uuid(), 'coupon_id' => $f->ids['coupon'], 'order_id' => $f->orders['O1'], 'customer_id' => $f->ids['reg'], 'discount_amount' => '100.00',
        ]);

        foreach ([['PATHAO', 'Pathao', 1], ['STEADFAST', 'Steadfast', 2], ['TESTEX', 'Test Express', 9]] as [$code, $name, $order]) {
            DB::table('couriers')->insertOrIgnore(['code' => $code, 'name' => $name, 'adapter_key' => strtolower($code), 'display_order' => $order]);
        }
        $f->ship('O1', 'DELIVERED', 'PATHAO');
        $f->ship('O7', 'RETURNED', 'PATHAO');
        $f->ship('O8', 'DELIVERY_FAILED', 'STEADFAST');
        $f->ship('O5', 'CREATION_FAILED', 'STEADFAST');

        return $f;
    }

    /** One order with a single line. Statuses are INSERTED (the status triggers guard UPDATEs only). */
    public function order(
        string $key, string $customer, string $method, string $status, string $pay, int $total, string $at,
        ?int $subtotal = null, int $shipping = 0, ?int $discount = null, bool $coupon = false,
        string $product = 'productA', int $qty = 1, ?int $line = null,
    ): string {
        $id = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $id, 'order_number' => $key.'-'.Str::upper(Str::random(4)), 'customer_id' => $this->ids[$customer],
            'payment_method' => $method, 'order_status' => $status, 'payment_status' => $pay,
            'subtotal' => $subtotal ?? $total, 'shipping_amount' => $shipping, 'discount_amount' => $discount,
            'coupon_id' => $coupon ? $this->ids['coupon'] : null, 'total_amount' => $total,
            'full_name' => 'Order Tester', 'phone_number' => '01711111111', 'detailed_address' => 'House 1',
            'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('order_items')->insert([
            'id' => (string) Str::uuid(), 'order_id' => $id, 'product_id' => $this->ids[$product],
            'product_variant_id' => $this->ids[$product === 'productB' ? 'variantB' : 'variantA'],
            'product_name' => 'Item', 'unit_price' => '100.00', 'quantity' => $qty, 'line_total' => $line ?? $total,
        ]);

        return $this->orders[$key] = $id;
    }

    public function ship(string $order, string $status, string $courier): void
    {
        DB::table('shipments')->insert(['id' => (string) Str::uuid(), 'order_id' => $this->orders[$order], 'shipment_status' => $status, 'courier' => $courier]);
    }
}
