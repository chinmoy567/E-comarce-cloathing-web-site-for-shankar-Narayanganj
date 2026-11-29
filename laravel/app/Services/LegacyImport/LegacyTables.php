<?php

namespace App\Services\LegacyImport;

/**
 * What the legacy import knows about the tables (spec 23 §5.2 export order, §5.3 rules).
 * The order is the foreign-key order of the export, so every parent is loaded first.
 */
final class LegacyTables
{
    /** Export / import order (spec 23 §5.2 step 3). */
    public const ORDER = [
        'geo_divisions', 'geo_districts', 'geo_upazilas', 'customers', 'users', 'permissions',
        'user_permissions', 'categories', 'products', 'product_attributes', 'product_attribute_values',
        'product_variants', 'product_variant_values', 'storage_objects', 'product_images', 'couriers',
        'courier_location_mappings', 'shipping_zones', 'shipping_zone_districts', 'shipping_rates',
        'shipping_unmatched_districts', 'coupons', 'coupon_products', 'coupon_categories', 'campaigns',
        'homepage_sections', 'homepage_section_products', 'homepage_section_categories',
        'campaign_products', 'campaign_categories', 'orders', 'order_items', 'coupon_usages',
        'order_status_history', 'shipments', 'courier_requests', 'shipment_sync_events',
        'courier_webhook_deliveries', 'customer_risk_checks', 'meta_pixels', 'meta_event_log', 'carts',
        'cart_items', 'wishlist_items', 'email_verification_tokens', 'one_time_codes', 'audit_logs',
        'report_daily_sales', 'report_exports',
    ];

    /** May be left out of an export: expired rows are not worth moving (spec 23 §5.2 step 4, O-6). */
    public const OPTIONAL = ['email_verification_tokens', 'one_time_codes'];

    /** Rows seeded by `migrate` that the export overwrites by upsert on the primary key. */
    public const UPSERT = ['permissions' => 'key', 'couriers' => 'code'];

    /**
     * Rows seeded by `migrate` / `migrate --seed` whose ids differ from the legacy ids, so they
     * are replaced instead of merged. Listed child first, the order they are deleted in.
     */
    public const REPLACE = [
        'shipping_rates', 'shipping_zone_districts', 'shipping_zones',
        'geo_upazilas', 'geo_districts', 'geo_divisions',
    ];

    /** Self / staff references loaded as NULL and set in a second pass (spec 23 §5.3). */
    public const DEFERRED_REFERENCES = [
        'categories' => ['parent_id'],
        'users' => ['created_by'],
        'user_permissions' => ['granted_by'],
    ];

    /** Every row of these tables is spot-checked, not a sample (spec 23 §5.4 step 3). */
    public const FULL_CHECK = ['permissions', 'couriers', 'shipping_zones', 'shipping_rates', 'meta_pixels'];

    /** The money sums the manifest carries (spec 23 §5.2 step 6): "table.column". */
    public const MONEY = [
        'orders.subtotal', 'orders.discount_amount', 'orders.shipping_amount', 'orders.total_amount',
        'order_items.line_total', 'coupon_usages.discount_amount',
    ];

    /** Tables that must be empty before an import starts. */
    public static function mustBeEmpty(): array
    {
        return array_values(array_diff(self::ORDER, array_keys(self::UPSERT), self::REPLACE));
    }
}
