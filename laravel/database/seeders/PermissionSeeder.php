<?php

namespace Database\Seeders;

use App\Enums\PermissionKey;
use App\Enums\PermissionTier;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The permission catalogue from 06-rbac.md §5.18 (spec 02). Idempotent: an upsert
 * on key, so running it again changes nothing. If this list and §5.18 ever
 * disagree, §5.18 wins and this list is corrected.
 *
 * Admin is YES for every row. is_administrative marks the §5.17 administrative
 * permissions (manager accounts, roles, permissions, system/RBAC configuration).
 */
class PermissionSeeder extends Seeder
{
    /** key => [label, manager tier, is_administrative] */
    public const CATALOGUE = [
        'dashboard.view' => ['Dashboard View', PermissionTier::YES, false],
        'analytics.view' => ['Analytics View', PermissionTier::ASSIGNED, false],
        'audit.view' => ['Audit Log View', PermissionTier::ASSIGNED, false],
        'product.create' => ['Product Create', PermissionTier::YES, false],
        'product.update' => ['Product Update', PermissionTier::YES, false],
        'product.delete' => ['Product Delete', PermissionTier::ASSIGNED, false],
        'category.manage' => ['Category Management', PermissionTier::YES, false],
        'product.image.manage' => ['Product Image Management', PermissionTier::YES, false],
        'product.attribute.manage' => ['Size / Colour Management', PermissionTier::YES, false],
        'product.variant.manage' => ['Variant Management', PermissionTier::YES, false],
        'product.price.manage' => ['Price Management', PermissionTier::YES, false],
        'inventory.manage' => ['Inventory Management', PermissionTier::YES, false],
        'product.visibility.manage' => ['Product Visibility', PermissionTier::YES, false],
        'order.view' => ['Order View', PermissionTier::YES, false],
        'order.update' => ['Order Update', PermissionTier::ASSIGNED, false],
        'order.confirm' => ['Order Confirmation', PermissionTier::YES, false],
        'order.cancel' => ['Order Cancellation', PermissionTier::ASSIGNED, false],
        'payment.view' => ['bKash Payment View', PermissionTier::YES, false],
        'payment.verify' => ['bKash Payment Verification', PermissionTier::YES, false],
        'payment.reject' => ['bKash Payment Rejection', PermissionTier::YES, false],
        'payment.review' => ['Payment Resubmission Review', PermissionTier::YES, false],
        'order.cod.confirm' => ['COD Order Confirmation', PermissionTier::YES, false],
        'customer.view' => ['Customer View', PermissionTier::YES, false],
        'customer.update' => ['Customer Update', PermissionTier::ASSIGNED, false],
        'customer.risk.check' => ['Customer Risk Check', PermissionTier::YES, false],
        'shipment.view' => ['Shipment View', PermissionTier::YES, false],
        'shipment.create' => ['Shipment Creation', PermissionTier::YES, false],
        'courier.select' => ['Courier Selection', PermissionTier::YES, false],
        'shipment.track' => ['Shipment Tracking', PermissionTier::YES, false],
        'shipment.retry' => ['Shipment Retry', PermissionTier::YES, false],
        'shipment.courier.change' => ['Change Courier', PermissionTier::YES, false],
        'courier.manage' => ['Courier Configuration', PermissionTier::ASSIGNED, false],
        'cms.manage' => ['CMS Management', PermissionTier::ASSIGNED, false],
        'user.manager.create' => ['Manager Create', PermissionTier::NO, true],
        'user.manager.update' => ['Manager Update', PermissionTier::NO, true],
        'user.manager.delete' => ['Manager Delete', PermissionTier::NO, true],
        'permission.assign' => ['Manager Permission Assignment', PermissionTier::NO, true],
        'role.manage' => ['Role Management', PermissionTier::NO, true],
        'permission.manage' => ['Permission Management', PermissionTier::NO, true],
        'system.configure' => ['System Configuration', PermissionTier::NO, true],
        'rbac.configure' => ['RBAC Configuration', PermissionTier::NO, true],
        'coupon.view' => ['Coupon View', PermissionTier::YES, false],
        'coupon.create' => ['Coupon Create', PermissionTier::ASSIGNED, false],
        'coupon.update' => ['Coupon Update', PermissionTier::ASSIGNED, false],
        'coupon.status' => ['Coupon Activate/Deactivate', PermissionTier::ASSIGNED, false],
        'coupon.delete' => ['Coupon Delete/Archive', PermissionTier::ASSIGNED, false],
        'coupon.usage.view' => ['Coupon Usage View', PermissionTier::YES, false],
    ];

    public function run(): void
    {
        $rows = [];
        foreach (self::CATALOGUE as $key => [$label, $managerTier, $administrative]) {
            $rows[] = [
                'key' => PermissionKey::from($key)->value,
                'label' => $label,
                'admin_tier' => PermissionTier::YES->value,
                'manager_tier' => $managerTier->value,
                'is_administrative' => $administrative,
            ];
        }

        DB::table('permissions')->upsert($rows, ['key'], ['label', 'admin_tier', 'manager_tier', 'is_administrative']);
    }
}
