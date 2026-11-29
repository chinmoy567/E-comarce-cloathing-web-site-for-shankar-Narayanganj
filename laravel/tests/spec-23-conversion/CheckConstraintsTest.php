<?php

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RawSql;

/*
| Spec 23 tests required #4: the database itself refuses bad rows, not only the
| Form Requests. Every write is raw SQL (shape S3). Value-set CHECKs compare
| with COLLATE utf8mb4_bin, so a lower-case value is refused like an unknown one,
| and the code/pcode REGEXP CHECKs are case-sensitive for the same reason.
| Spec 05 catalogue cases live in spec-05-catalogue/CatalogueSchemaTest.
*/

uses(RefreshDatabase::class);

function spec23CouponRow(array $overrides = []): array
{
    return array_merge([
        'code' => 'C'.uniqid(), 'name' => 'c', 'discount_type' => 'PERCENTAGE', 'discount_value' => 10,
        'starts_at' => '2026-01-01 00:00:00', 'expires_at' => '2027-01-01 00:00:00',
    ], $overrides);
}

function spec23OrderRow(array $overrides = []): array
{
    return array_merge([
        'order_number' => 'O'.uniqid(), 'customer_id' => Customer::factory()->create()->id,
        'payment_method' => 'COD', 'order_status' => 'COD_VERIFICATION_PENDING', 'payment_status' => 'PENDING_COLLECTION',
        'subtotal' => 1000, 'shipping_amount' => 60, 'total_amount' => 1060,
    ], $overrides);
}

describe('coupons', function () {
    it('rejects an invalid coupon', function (array $overrides, string $constraint) {
        RawSql::assertRejected(fn () => RawSql::insertRow('coupons', spec23CouponRow($overrides)), RawSql::CHECK_VIOLATION, $constraint);
    })->with([
        'percentage over 100' => [['discount_value' => 101], 'coupons_percentage_max_100_check'],
        'zero discount' => [['discount_value' => 0], 'coupons_discount_value_positive_check'],
        'expires before it starts' => [['expires_at' => '2025-12-31 00:00:00'], 'coupons_expires_after_starts_check'],
        'expires when it starts' => [['expires_at' => '2026-01-01 00:00:00'], 'coupons_expires_after_starts_check'],
        'maximum on a fixed amount' => [['discount_type' => 'FIXED_AMOUNT', 'discount_value' => 100, 'maximum_discount_amount' => 50], 'coupons_max_discount_percentage_only_check'],
        'specific customer without id' => [['customer_eligibility' => 'SPECIFIC_CUSTOMER'], 'coupons_specific_customer_requires_id_check'],
        'zero usage limit' => [['usage_limit' => 0], 'coupons_usage_limit_positive_check'],
        'zero per-customer limit' => [['per_customer_limit' => 0], 'coupons_per_customer_limit_positive_check'],
        'lower-case status' => [['status' => 'active'], 'coupons_status_check'],
        'EXPIRED stored as a status' => [['status' => 'EXPIRED'], 'coupons_status_check'],
    ]);

    it('accepts a valid percentage coupon up to 100 percent with a cap', function () {
        RawSql::insertRow('coupons', spec23CouponRow(['discount_value' => 100, 'maximum_discount_amount' => 500]));

        expect(DB::table('coupons')->count())->toBe(1);
    });

    it('refuses a usage count below zero', function () {
        $id = RawSql::insertRow('coupons', spec23CouponRow());

        expect(fn () => DB::table('coupons')->where('id', $id)->decrement('usage_count'))
            ->toThrow(QueryException::class, 'out of range');
    });
});

describe('orders', function () {
    it('rejects an invalid order', function (array $overrides, string $constraint) {
        RawSql::assertRejected(fn () => RawSql::insertRow('orders', spec23OrderRow($overrides)), RawSql::CHECK_VIOLATION, $constraint);
    })->with([
        'total that does not add up' => [['total_amount' => 1000], 'orders_total_composition_check'],
        'negative subtotal' => [['subtotal' => -1, 'total_amount' => 59], 'orders_subtotal_check'],
        'negative shipping' => [['shipping_amount' => -60, 'total_amount' => 940], 'orders_shipping_amount_check'],
        'SHIPPED as an order status' => [['order_status' => 'SHIPPED'], 'orders_order_status_check'],
        'lower-case payment method' => [['payment_method' => 'cod'], 'orders_payment_method_check'],
        'unknown payment status' => [['payment_status' => 'REFUNDED'], 'orders_payment_status_check'],
    ]);

    it('accepts a total of subtotal minus discount plus shipping', function () {
        RawSql::insertRow('orders', spec23OrderRow(['discount_amount' => 100, 'total_amount' => 960]));

        expect(DB::table('orders')->count())->toBe(1);
    });

    it('rejects a non-positive order line quantity', function () {
        $order = Order::factory()->create();
        $variant = ProductVariant::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('order_items', [
            'order_id' => $order->id, 'product_id' => $variant->product_id, 'product_variant_id' => $variant->id,
            'product_name' => 'x', 'unit_price' => 100, 'quantity' => 0, 'line_total' => 0,
        ]), RawSql::CHECK_VIOLATION, 'order_items_quantity_positive_check');
    });

    it('rejects an unknown status_field in the history', function () {
        $order = Order::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('order_status_history', [
            'order_id' => $order->id, 'status_field' => 'ORDER', 'new_status' => 'CONFIRMED', 'actor_type' => 'SYSTEM',
        ]), RawSql::CHECK_VIOLATION, 'order_status_history_status_field_check');
    });
});

describe('cart and wishlist', function () {
    it('rejects a cart quantity outside 1..99', function (int $quantity) {
        $cart = RawSql::insertRow('carts', ['token_hash' => str_repeat('b', 64)]);
        $variant = ProductVariant::factory()->create();

        RawSql::assertRejected(
            fn () => RawSql::insertRow('cart_items', ['cart_id' => $cart, 'product_variant_id' => $variant->id, 'quantity' => $quantity]),
            RawSql::CHECK_VIOLATION,
            'cart_items_quantity_check',
        );
    })->with([0, -1, 100]);

    it('rejects an unknown cart status', function () {
        RawSql::assertRejected(fn () => RawSql::insertRow('carts', ['token_hash' => str_repeat('c', 64), 'status' => 'MERGED']), RawSql::CHECK_VIOLATION, 'carts_status_check');
    });
});

describe('shipments and courier data', function () {
    it('rejects an unknown or lower-case shipment status', function (string $status) {
        $order = Order::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('shipments', ['order_id' => $order->id, 'shipment_status' => $status]), RawSql::CHECK_VIOLATION, 'shipments_shipment_status_check');
    })->with(['LOST', 'in_transit']);

    it('rejects a shipment on a courier that is not in the registry', function () {
        $order = Order::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('shipments', ['order_id' => $order->id, 'courier' => 'REDX']), RawSql::FK_PARENT_MISSING, 'shipments_courier_fkey');
    });

    it('rejects a courier code that is not upper-case', function (string $code) {
        RawSql::assertRejected(
            fn () => RawSql::insertRow('couriers', ['code' => $code, 'name' => 'x', 'adapter_key' => 'x'], withId: false),
            RawSql::CHECK_VIOLATION,
            'couriers_code_format',
        );
    })->with(['redx', 'R', '1REDX']);

    it('applies the skip_reason shape: applied has none, skipped needs one', function (bool $applied, ?string $reason) {
        RawSql::assertRejected(fn () => RawSql::insertRow('shipment_sync_events', [
            'courier_code' => 'PATHAO', 'source' => 'POLL', 'dedupe_key' => 'k', 'applied' => $applied, 'skip_reason' => $reason,
        ]), RawSql::CHECK_VIOLATION, 'shipment_sync_events_skip_reason_(shape|check)');
    })->with([
        'applied with a reason' => [true, 'DUPLICATE'],
        'skipped without a reason' => [false, null],
        'skipped with an unknown reason' => [false, 'LATE'],
    ]);

    it('rejects an unknown courier request operation', function () {
        $shipment = Shipment::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('courier_requests', [
            'shipment_id' => $shipment->id, 'courier_code' => 'PATHAO', 'operation' => 'RETURN',
            'request_digest' => str_repeat('d', 64), 'succeeded' => true,
        ]), RawSql::CHECK_VIOLATION, 'courier_requests_operation_check');
    });
});

describe('shipping rates', function () {
    $rate = fn (array $overrides) => fn () => RawSql::insertRow('shipping_rates', array_merge([
        'zone_id' => DB::table('shipping_zones')->value('id'), 'strategy' => 'FLAT', 'flat_amount' => 50,
    ], $overrides));

    it('rejects an invalid rate', function (array $overrides, string $constraint) use ($rate) {
        RawSql::assertRejected($rate($overrides), RawSql::CHECK_VIOLATION, $constraint);
    })->with([
        'negative amount' => [['flat_amount' => -1], 'shipping_rates_flat_amount_check'],
        'threshold strategy without a threshold' => [['strategy' => 'FREE_OVER_THRESHOLD'], 'shipping_rates_threshold_check'],
        'threshold on a flat rate' => [['free_over_amount' => 2000], 'shipping_rates_threshold_check'],
        'unknown strategy' => [['strategy' => 'WEIGHT'], 'shipping_rates_strategy_check'],
    ]);

    it('rejects a blank district', function () {
        RawSql::assertRejected(fn () => RawSql::insertRow('shipping_zone_districts', [
            'zone_id' => DB::table('shipping_zones')->value('id'), 'district' => '   ',
        ], withId: false), RawSql::CHECK_VIOLATION, 'shipping_zone_districts_district_check');
    });
});

describe('cms, meta, risk, storage, reports', function () {
    it('rejects a campaign or section that ends before it starts', function (string $table) {
        $row = $table === 'campaigns'
            ? ['name' => 'c', 'slug' => 'c-'.uniqid()]
            : ['section_type' => 'HERO', 'display_order' => 1];

        RawSql::assertRejected(
            fn () => RawSql::insertRow($table, $row + ['starts_at' => '2026-02-01 00:00:00', 'ends_at' => '2026-01-01 00:00:00']),
            RawSql::CHECK_VIOLATION,
            "{$table}_ends_after_starts_check",
        );
    })->with(['campaigns', 'homepage_sections']);

    it('rejects a negative display order and an unknown section type', function () {
        RawSql::assertRejected(fn () => RawSql::insertRow('homepage_sections', ['section_type' => 'HERO', 'display_order' => -1]), RawSql::CHECK_VIOLATION, 'homepage_sections_display_order_nonnegative_check');
        RawSql::assertRejected(fn () => RawSql::insertRow('homepage_sections', ['section_type' => 'VIDEO', 'display_order' => 1]), RawSql::CHECK_VIOLATION, 'homepage_sections_section_type_check');
    });

    it('rejects an invalid Meta pixel', function (array $overrides, string $constraint) {
        RawSql::assertRejected(fn () => RawSql::insertRow('meta_pixels', array_merge([
            'label' => 'Main', 'pixel_id' => '1234567890', 'access_token_ciphertext' => 'x',
        ], $overrides)), RawSql::CHECK_VIOLATION, $constraint);
    })->with([
        'letters in the pixel id' => [['pixel_id' => '12345abc'], 'meta_pixels_pixel_id_format'],
        'pixel id too short' => [['pixel_id' => '1234'], 'meta_pixels_pixel_id_format'],
        'blank label' => [['label' => '  '], 'meta_pixels_label_len'],
        'bad test event code' => [['test_event_code' => 'TEST 1'], 'meta_pixels_test_code_format'],
    ]);

    it('rejects an unknown risk level and an unknown Meta event status', function () {
        $customer = Customer::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('customer_risk_checks', [
            'customer_id' => $customer->id, 'phone_number' => $customer->phone_number, 'provider' => 'x', 'risk_level' => 'SAFE',
        ]), RawSql::CHECK_VIOLATION, 'customer_risk_checks_risk_level_check');
        RawSql::assertRejected(fn () => RawSql::insertRow('meta_event_log', [
            'event_id' => 'e', 'event_name' => 'PageView', 'channel' => 'server', 'status' => 'QUEUED',
        ]), RawSql::CHECK_VIOLATION, 'meta_event_log_status_check');
    });

    it('rejects an empty stored file and an unknown visibility', function () {
        $row = ['bucket' => 'public', 'object_path' => 'a.webp', 'visibility' => 'PUBLIC', 'mime_type' => 'image/webp', 'byte_size' => 1, 'checksum_sha256' => str_repeat('e', 64)];

        RawSql::assertRejected(fn () => RawSql::insertRow('storage_objects', ['byte_size' => 0] + $row), RawSql::CHECK_VIOLATION, 'storage_objects_byte_size_positive_check');
        RawSql::assertRejected(fn () => RawSql::insertRow('storage_objects', ['visibility' => 'SHARED'] + $row), RawSql::CHECK_VIOLATION, 'storage_objects_visibility_check');
    });

    it('rejects a report export with a reversed range or an unknown report', function () {
        $user = User::factory()->admin()->create();
        $row = ['requested_by' => $user->id, 'report' => 'sales-summary', 'range_from' => '2026-01-01', 'range_to' => '2026-01-31'];

        RawSql::assertRejected(fn () => RawSql::insertRow('report_exports', ['range_to' => '2025-12-31'] + $row), RawSql::CHECK_VIOLATION, 'report_exports_range_check');
        RawSql::assertRejected(fn () => RawSql::insertRow('report_exports', ['report' => 'profit'] + $row), RawSql::CHECK_VIOLATION, 'report_exports_report_check');
    });

    it('rejects an unknown one-time code purpose', function () {
        $user = User::factory()->create();

        RawSql::assertRejected(fn () => RawSql::insertRow('one_time_codes', [
            'purpose' => 'LOGIN', 'user_id' => $user->id, 'destination_hash' => str_repeat('f', 64), 'code_hash' => 'h', 'expires_at' => '2030-01-01 00:00:00',
        ]), RawSql::CHECK_VIOLATION, 'one_time_codes_purpose_check');
    });
});

it('keeps a product priced at zero or more', function () {
    RawSql::assertRejected(fn () => Product::factory()->create(['base_price' => -1]), RawSql::CHECK_VIOLATION, 'products_base_price_check');
});
