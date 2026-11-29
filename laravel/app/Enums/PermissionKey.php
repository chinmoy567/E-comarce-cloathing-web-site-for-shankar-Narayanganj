<?php

namespace App\Enums;

/**
 * The 47 permission keys of 06-rbac.md §5.16 / §5.18 (spec 02). Use these
 * instead of typing permission strings; a test checks this list against the
 * seeded permissions table.
 */
enum PermissionKey: string
{
    case DASHBOARD_VIEW = 'dashboard.view';
    case ANALYTICS_VIEW = 'analytics.view';
    case AUDIT_VIEW = 'audit.view';
    case PRODUCT_CREATE = 'product.create';
    case PRODUCT_UPDATE = 'product.update';
    case PRODUCT_DELETE = 'product.delete';
    case CATEGORY_MANAGE = 'category.manage';
    case PRODUCT_IMAGE_MANAGE = 'product.image.manage';
    case PRODUCT_ATTRIBUTE_MANAGE = 'product.attribute.manage';
    case PRODUCT_VARIANT_MANAGE = 'product.variant.manage';
    case PRODUCT_PRICE_MANAGE = 'product.price.manage';
    case INVENTORY_MANAGE = 'inventory.manage';
    case PRODUCT_VISIBILITY_MANAGE = 'product.visibility.manage';
    case ORDER_VIEW = 'order.view';
    case ORDER_UPDATE = 'order.update';
    case ORDER_CONFIRM = 'order.confirm';
    case ORDER_CANCEL = 'order.cancel';
    case PAYMENT_VIEW = 'payment.view';
    case PAYMENT_VERIFY = 'payment.verify';
    case PAYMENT_REJECT = 'payment.reject';
    case PAYMENT_REVIEW = 'payment.review';
    case ORDER_COD_CONFIRM = 'order.cod.confirm';
    case CUSTOMER_VIEW = 'customer.view';
    case CUSTOMER_UPDATE = 'customer.update';
    case CUSTOMER_RISK_CHECK = 'customer.risk.check';
    case SHIPMENT_VIEW = 'shipment.view';
    case SHIPMENT_CREATE = 'shipment.create';
    case COURIER_SELECT = 'courier.select';
    case SHIPMENT_TRACK = 'shipment.track';
    case SHIPMENT_RETRY = 'shipment.retry';
    case SHIPMENT_COURIER_CHANGE = 'shipment.courier.change';
    case COURIER_MANAGE = 'courier.manage';
    case CMS_MANAGE = 'cms.manage';
    case USER_MANAGER_CREATE = 'user.manager.create';
    case USER_MANAGER_UPDATE = 'user.manager.update';
    case USER_MANAGER_DELETE = 'user.manager.delete';
    case PERMISSION_ASSIGN = 'permission.assign';
    case ROLE_MANAGE = 'role.manage';
    case PERMISSION_MANAGE = 'permission.manage';
    case SYSTEM_CONFIGURE = 'system.configure';
    case RBAC_CONFIGURE = 'rbac.configure';
    case COUPON_VIEW = 'coupon.view';
    case COUPON_CREATE = 'coupon.create';
    case COUPON_UPDATE = 'coupon.update';
    case COUPON_STATUS = 'coupon.status';
    case COUPON_DELETE = 'coupon.delete';
    case COUPON_USAGE_VIEW = 'coupon.usage.view';
}
