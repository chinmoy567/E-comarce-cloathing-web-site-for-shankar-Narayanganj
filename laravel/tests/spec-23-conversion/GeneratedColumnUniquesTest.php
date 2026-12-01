<?php

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Spec 23 tests required #2: one case per §4.2 row that uses a generated column
| (PostgreSQL partial unique indexes have no MySQL equivalent). Each proves the
| duplicate is rejected by the database AND the allowed duplicate is accepted.
| users.system_admin_flag is covered in spec-01-auth/IdentitySchemaTest.
|
| Five of these columns are VIRTUAL rather than STORED, because MySQL refuses a
| stored generated column whose base column has an ON DELETE CASCADE / SET NULL
| foreign key. The cascade cases below prove the foreign keys still act.
*/

uses(RefreshDatabase::class);

describe('product_images: one primary image per product', function () {
    it('rejects a second primary image', function () {
        $product = Product::factory()->create();
        RawSql::insertRow('product_images', ['product_id' => $product->id, 'storage_path' => '/a.webp', 'is_primary' => true]);

        RawSql::assertRejected(
            fn () => RawSql::insertRow('product_images', ['product_id' => $product->id, 'storage_path' => '/b.webp', 'is_primary' => true]),
            RawSql::DUPLICATE_KEY,
            'product_images_one_primary_per_product_key',
        );
    });

    it('accepts many non-primary images and one primary on each product', function () {
        [$a, $b] = Product::factory()->count(2)->create();
        foreach ([[$a, false], [$a, false], [$a, true], [$b, true]] as [$product, $primary]) {
            RawSql::insertRow('product_images', ['product_id' => $product->id, 'storage_path' => '/x.webp', 'is_primary' => $primary]);
        }

        expect(DB::table('product_images')->count())->toBe(4);
    });

    it('still cascades the delete of a product to its images', function () {
        $product = Product::factory()->create();
        RawSql::insertRow('product_images', ['product_id' => $product->id, 'storage_path' => '/a.webp', 'is_primary' => true]);

        DB::table('products')->where('id', $product->id)->delete();

        expect(DB::table('product_images')->count())->toBe(0);
    });
});

describe('coupons: code unique after trim and upper-case', function () {
    $coupon = fn (string $code) => fn () => RawSql::insertRow('coupons', [
        'code' => $code, 'name' => 'c', 'discount_type' => 'PERCENTAGE', 'discount_value' => 10,
        'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00',
    ]);

    it('rejects the same code in another case or with spaces', function (string $second) use ($coupon) {
        $coupon('SAVE20')();

        RawSql::assertRejected($coupon($second), RawSql::DUPLICATE_KEY, 'coupons_code_unique');
    })->with(['save20', ' SAVE20 ', 'Save20']);

    it('accepts a different code', function () use ($coupon) {
        $coupon('SAVE20')();
        $coupon('SAVE21')();

        expect(DB::table('coupons')->pluck('code_normalized')->sort()->values()->all())->toBe(['SAVE20', 'SAVE21']);
    });
});

describe('meta_event_log: Purchase once per order and pixel', function () {
    $event = fn (?string $orderId, ?string $pixel, string $name = 'Purchase') => fn () => RawSql::insertRow('meta_event_log', [
        'event_id' => 'evt-'.uniqid(), 'event_name' => $name, 'order_id' => $orderId,
        'pixel_id' => $pixel, 'channel' => 'server', 'status' => 'SENT',
    ]);

    it('rejects a second Purchase for the same order and pixel', function (?string $pixel) use ($event) {
        $order = Order::factory()->create();
        $event($order->id, $pixel)();

        RawSql::assertRejected($event($order->id, $pixel), RawSql::DUPLICATE_KEY, 'meta_event_log_purchase_once_per_pixel_key');
    })->with(['a pixel' => '1234567890', 'no pixel (legacy rows)' => null]);

    it('accepts one Purchase per pixel, repeated non-Purchase events and order-less events', function () use ($event) {
        $order = Order::factory()->create();
        $event($order->id, '1111111111')();
        $event($order->id, '2222222222')();
        $event($order->id, null)();
        $event($order->id, '1111111111', 'InitiateCheckout')();
        $event($order->id, '1111111111', 'InitiateCheckout')();
        $event(null, '1111111111')();
        $event(null, '1111111111')();

        expect(DB::table('meta_event_log')->count())->toBe(7);
    });

    it('still sets order_id to NULL when the order is deleted', function () use ($event) {
        $order = Order::factory()->create();
        $event($order->id, '1111111111')();

        DB::table('orders')->where('id', $order->id)->delete();

        expect(DB::table('meta_event_log')->value('order_id'))->toBeNull()
            ->and(DB::table('meta_event_log')->value('purchase_once_key'))->toBeNull();
    });
});

describe('shipment_sync_events: one applied event per shipment and dedupe key', function () {
    $sync = fn (?string $shipmentId, bool $applied, string $key = 'k1') => fn () => RawSql::insertRow('shipment_sync_events', [
        'shipment_id' => $shipmentId, 'courier_code' => 'PATHAO', 'source' => 'WEBHOOK',
        'dedupe_key' => $key, 'applied' => $applied, 'skip_reason' => $applied ? null : 'INVALID_TRANSITION',
    ]);

    it('rejects a second applied event with the same key', function () use ($sync) {
        $shipment = Shipment::factory()->create();
        $sync($shipment->id, true)();

        RawSql::assertRejected($sync($shipment->id, true), RawSql::DUPLICATE_KEY, 'shipment_sync_events_applied_uq');
    });

    it('accepts skipped repeats, a later applied copy, and unknown-shipment events', function () use ($sync) {
        $shipment = Shipment::factory()->create();
        $sync($shipment->id, false)();
        $sync($shipment->id, false)();
        $sync($shipment->id, true)();
        $sync($shipment->id, true, 'k2')();
        $sync(null, true)();
        $sync(null, true)();

        expect(DB::table('shipment_sync_events')->count())->toBe(6);
    });

    it('still sets shipment_id to NULL when the shipment is deleted', function () use ($sync) {
        $shipment = Shipment::factory()->create();
        $sync($shipment->id, true)();

        DB::table('shipments')->where('id', $shipment->id)->delete();

        expect(DB::table('shipment_sync_events')->value('shipment_id'))->toBeNull();
    });
});

describe('shipping_zones: exactly one default zone', function () {
    it('rejects a second default zone (the seed already has one)', function () {
        expect(DB::table('shipping_zones')->where('is_default', true)->count())->toBe(1);

        RawSql::assertRejected(
            fn () => RawSql::insertRow('shipping_zones', ['code' => 'SECOND_DEFAULT', 'name' => 'x', 'is_default' => true]),
            RawSql::DUPLICATE_KEY,
            'shipping_zones_single_default_key',
        );
    });

    it('accepts any number of non-default zones', function () {
        RawSql::insertRow('shipping_zones', ['code' => 'EXTRA_ONE', 'name' => 'x', 'is_default' => false]);
        RawSql::insertRow('shipping_zones', ['code' => 'EXTRA_TWO', 'name' => 'y', 'is_default' => false]);

        expect(DB::table('shipping_zones')->where('is_default', false)->count())->toBe(4);
    });
});

describe('shipping_zone_districts: one zone per district and metro flag', function () {
    $district = fn (string $name, bool $metro) => fn () => RawSql::insertRow('shipping_zone_districts', [
        'zone_id' => DB::table('shipping_zones')->where('code', 'DHAKA_SUBURB')->value('id'),
        'district' => $name, 'metro_only' => $metro,
    ], withId: false);

    it('rejects the same district in another case or with spaces', function (string $name) use ($district) {
        // The seed maps Gazipur (metro_only = false).
        RawSql::assertRejected($district($name, false), RawSql::DUPLICATE_KEY, 'shipping_zone_districts_district_metro_key');
    })->with(['Gazipur', 'gazipur', ' GAZIPUR ']);

    it('accepts the same district at the other metro specificity', function () use ($district) {
        $district('Gazipur', true)();

        expect(DB::table('shipping_zone_districts')->where('district_key', 'gazipur')->count())->toBe(2);
    });
});

describe('carts: one active cart per customer', function () {
    $cart = fn (string $customerId, string $status) => fn () => RawSql::insertRow('carts', ['customer_id' => $customerId, 'status' => $status]);

    it('rejects a second active cart', function () use ($cart) {
        $customer = Customer::factory()->registered()->create();
        $cart($customer->id, 'ACTIVE')();

        RawSql::assertRejected($cart($customer->id, 'ACTIVE'), RawSql::DUPLICATE_KEY, 'carts_one_active_per_customer_key');
    });

    it('accepts several converted or abandoned carts beside the active one', function () use ($cart) {
        $customer = Customer::factory()->registered()->create();
        foreach (['CONVERTED', 'CONVERTED', 'ABANDONED', 'ACTIVE'] as $status) {
            $cart($customer->id, $status)();
        }

        expect(DB::table('carts')->count())->toBe(4);
    });

    it('still cascades the delete of a customer to the carts', function () use ($cart) {
        $customer = Customer::factory()->registered()->create();
        $cart($customer->id, 'ACTIVE')();

        DB::table('customers')->where('id', $customer->id)->delete();

        expect(DB::table('carts')->count())->toBe(0);
    });
});

describe('one_time_codes: one live code per purpose and user', function () {
    $code = fn (string $userId, string $purpose = 'PASSWORD_RESET', array $extra = []) => fn () => RawSql::insertRow('one_time_codes', [
        'purpose' => $purpose, 'user_id' => $userId, 'destination_hash' => str_repeat('a', 64),
        'code_hash' => 'h', 'expires_at' => '2030-01-01 00:00:00',
    ] + $extra);

    it('rejects a second live code', function () use ($code) {
        $user = User::factory()->customer()->create();
        $code($user->id)();

        RawSql::assertRejected($code($user->id), RawSql::DUPLICATE_KEY, 'one_time_codes_one_live_per_user_key');
    });

    it('accepts consumed and invalidated codes beside a live one, and one live code per purpose', function () use ($code) {
        $user = User::factory()->customer()->create();
        $code($user->id, extra: ['consumed_at' => '2026-01-01 00:00:00'])();
        $code($user->id, extra: ['consumed_at' => '2026-01-02 00:00:00'])();
        $code($user->id, extra: ['invalidated_at' => '2026-01-03 00:00:00'])();
        $code($user->id)();
        $code($user->id, 'PHONE_VERIFICATION')();

        expect(DB::table('one_time_codes')->count())->toBe(5);
    });

    it('frees the slot once the live code is consumed', function () use ($code) {
        $user = User::factory()->customer()->create();
        $code($user->id)();
        DB::table('one_time_codes')->update(['consumed_at' => now()]);

        $code($user->id)();

        expect(DB::table('one_time_codes')->whereNotNull('live_key')->count())->toBe(1);
    });

    it('still cascades the delete of a user to the codes', function () use ($code) {
        $user = User::factory()->create();
        $code($user->id)();

        DB::table('users')->where('id', $user->id)->delete();

        expect(DB::table('one_time_codes')->count())->toBe(0);
    });
});

describe('plain uniques on nullable columns (§4.2 "WHERE col IS NOT NULL" rows)', function () {
    it('lets many rows have no SKU but rejects a repeated SKU', function () {
        Product::factory()->count(2)->create(['sku' => null]);
        Product::factory()->create(['sku' => 'SKU-1']);

        RawSql::assertRejected(fn () => Product::factory()->create(['sku' => 'SKU-1']), RawSql::DUPLICATE_KEY, 'products_sku_key');
    });

    it('lets many orders have no bKash transaction id but rejects a repeated one', function () {
        Order::factory()->count(2)->create(['bkash_transaction_id' => null]);
        Order::factory()->create(['bkash_transaction_id' => 'TRX123']);

        RawSql::assertRejected(fn () => Order::factory()->create(['bkash_transaction_id' => 'TRX123']), RawSql::DUPLICATE_KEY, 'orders_bkash_transaction_id_key');
        // Compared exactly, like PostgreSQL did: legacy '<script>' and '<SCRIPT>' test orders must both import.
        Order::factory()->create(['bkash_transaction_id' => 'trx123']);
    });

    it('rejects a repeated idempotency key', function () {
        Order::factory()->create(['idempotency_key' => 'idem-1']);

        RawSql::assertRejected(fn () => Order::factory()->create(['idempotency_key' => 'idem-1']), RawSql::DUPLICATE_KEY, 'orders_idempotency_key_key');
    });

    it('lets shipments without a consignment share a courier, but not a consignment id', function () {
        Shipment::factory()->count(2)->create(['courier' => 'PATHAO', 'courier_order_id' => null]);
        Shipment::factory()->create(['courier' => 'PATHAO', 'courier_order_id' => 'C-1']);
        Shipment::factory()->create(['courier' => 'STEADFAST', 'courier_order_id' => 'C-1']);

        RawSql::assertRejected(
            fn () => Shipment::factory()->create(['courier' => 'PATHAO', 'courier_order_id' => 'C-1']),
            RawSql::DUPLICATE_KEY,
            'shipments_courier_order_id_unique',
        );
    });
});
