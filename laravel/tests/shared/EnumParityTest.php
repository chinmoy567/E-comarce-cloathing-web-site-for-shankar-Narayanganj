<?php

use App\Enums\AccountType;
use App\Enums\ActorType;
use App\Enums\AreaUnitType;
use App\Enums\AttributeType;
use App\Enums\CartStatus;
use App\Enums\CmsStatus;
use App\Enums\CouponStatus;
use App\Enums\CourierOperation;
use App\Enums\CustomerEligibility;
use App\Enums\DiscountType;
use App\Enums\GeoLevel;
use App\Enums\MetaEventStatus;
use App\Enums\OrderStatus;
use App\Enums\OtpPurpose;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PermissionTier;
use App\Enums\ProductEligibility;
use App\Enums\ProductStatus;
use App\Enums\ReportExportStatus;
use App\Enums\ReportName;
use App\Enums\RiskLevel;
use App\Enums\SectionType;
use App\Enums\ShipmentStatus;
use App\Enums\ShippingStrategy;
use App\Enums\StatusField;
use App\Enums\StorageVisibility;
use App\Enums\SyncSkipReason;
use App\Enums\SyncSource;
use App\Enums\UserRole;
use App\Enums\WardUnitType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 02 "PHP backed enums mirroring every database value set" (port of legacy
| shared/enums.parity.test.ts). The PHP enums and the CHECK lists are written
| by hand on both sides, and nothing notices when a value is added on one side
| only, so this reads the live CHECK clauses from information_schema. Later
| specs add a row here for each new value set.
*/

uses(RefreshDatabase::class);

/** CHECK constraint name => backed enum it must mirror exactly (same values, same order). */
const ENUM_MIRRORS = [
    'users_role_check' => UserRole::class,
    'customers_account_type_check' => AccountType::class,
    'customers_area_unit_type_check' => AreaUnitType::class,
    'customers_ward_unit_type_check' => WardUnitType::class,
    'permissions_admin_tier_check' => PermissionTier::class,
    'permissions_manager_tier_check' => PermissionTier::class,
    'audit_logs_actor_type_check' => ActorType::class,
    // Step 3: the rest of the schema.
    'categories_status_check' => ProductStatus::class,
    'products_status_check' => ProductStatus::class,
    'product_attributes_type_check' => AttributeType::class,
    'storage_objects_visibility_check' => StorageVisibility::class,
    'one_time_codes_purpose_check' => OtpPurpose::class,
    'carts_status_check' => CartStatus::class,
    'coupons_discount_type_check' => DiscountType::class,
    'coupons_status_check' => CouponStatus::class,
    'coupons_customer_eligibility_check' => CustomerEligibility::class,
    'coupons_product_eligibility_check' => ProductEligibility::class,
    'shipping_rates_strategy_check' => ShippingStrategy::class,
    'orders_payment_method_check' => PaymentMethod::class,
    'orders_order_status_check' => OrderStatus::class,
    'orders_payment_status_check' => PaymentStatus::class,
    'orders_discount_type_check' => DiscountType::class,
    'orders_area_unit_type_check' => AreaUnitType::class,
    'orders_ward_unit_type_check' => WardUnitType::class,
    'order_status_history_status_field_check' => StatusField::class,
    'order_status_history_actor_type_check' => ActorType::class,
    'courier_location_mappings_geo_level_check' => GeoLevel::class,
    'shipments_shipment_status_check' => ShipmentStatus::class,
    'courier_requests_operation_check' => CourierOperation::class,
    'shipment_sync_events_source_check' => SyncSource::class,
    'shipment_sync_events_reported_status_check' => ShipmentStatus::class,
    'shipment_sync_events_skip_reason_check' => SyncSkipReason::class,
    'customer_risk_checks_risk_level_check' => RiskLevel::class,
    'campaigns_status_check' => CmsStatus::class,
    'homepage_sections_section_type_check' => SectionType::class,
    'homepage_sections_status_check' => CmsStatus::class,
    'meta_event_log_status_check' => MetaEventStatus::class,
    'report_exports_status_check' => ReportExportStatus::class,
    'report_exports_report_check' => ReportName::class,
];

/** @return array<string, list<string>> value-set CHECK name => its literal values, in order */
function valueSetChecks(): array
{
    $rows = DB::select(
        'SELECT constraint_name AS name, check_clause AS clause FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()'
    );

    $sets = [];
    foreach ($rows as $row) {
        // A value set is a CHECK that is only "col [COLLATE x] IN (...)". Shape,
        // format and range CHECKs (users_role_shape, ..._format) are not value sets.
        // MySQL 8.4 stores the clause as ((`role` collate utf8mb4_bin) in (_utf8mb4\'ADMIN\',...)).
        if (! preg_match('/^\(*`\w+`(?:\s+collate\s+\w+)?\)?\s+in\s+\(([^()]*)\)\)*$/i', $row->clause, $in)) {
            continue;
        }
        preg_match_all("/\\\\?'([^'\\\\]*)\\\\?'/", $in[1], $literals);
        $sets[$row->name] = $literals[1];
    }

    return $sets;
}

it('mirrors the database CHECK list exactly', function (string $constraint, string $enum) {
    $values = array_map(fn ($case) => $case->value, $enum::cases());

    expect(valueSetChecks())->toHaveKey($constraint)
        ->and(valueSetChecks()[$constraint])->toBe($values);
})->with(fn () => array_map(null, array_keys(ENUM_MIRRORS), array_values(ENUM_MIRRORS)));

it('declares no value-set CHECK without a PHP enum mirror', function () {
    $unmirrored = array_diff(array_keys(valueSetChecks()), array_keys(ENUM_MIRRORS));

    expect(array_values($unmirrored))->toBe([]);
});

it('holds exactly the three documented roles (§5.19)', function () {
    expect(array_map(fn ($c) => $c->value, UserRole::cases()))->toBe(['ADMIN', 'MANAGER', 'CUSTOMER'])
        ->and(UserRole::tryFrom('SUPER_ADMIN'))->toBeNull()
        ->and(UserRole::tryFrom('STAFF'))->toBeNull();
});

it('is case-sensitive like the database (lower-case values are not enum cases)', function () {
    expect(AccountType::tryFrom('guest'))->toBeNull()
        ->and(AreaUnitType::tryFrom('DISTRICT'))->toBeNull()
        ->and(WardUnitType::tryFrom(''))->toBeNull();
});
