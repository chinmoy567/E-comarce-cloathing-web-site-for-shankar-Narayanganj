<?php

use App\Http\Controllers\Admin\AttributeController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CategoryImageController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CourierConfigController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\HomepageSectionController;
use App\Http\Controllers\Admin\HomepageSupportController;
use App\Http\Controllers\Admin\ManagerController;
use App\Http\Controllers\Admin\MetaPixelController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PermissionCatalogueController;
use App\Http\Controllers\Admin\PrivateFileUrlController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductImageController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReportPageController;
use App\Http\Controllers\Admin\RiskCheckController;
use App\Http\Controllers\Admin\ShipmentController;
use App\Http\Controllers\Admin\ShippingController;
use App\Http\Controllers\Admin\VariantController;
use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RequirePasswordChanged;
use App\Http\Middleware\UseAdminGuard;
use Illuminate\Support\Facades\Route;

/*
| Back office (spec 03). Loaded in the web group (session, CSRF) under /admin.
|
| Every route except login runs auth:admin, so a customer-only session is
| redirected to /admin/login. A route's real gate is its can:<permission.key>
| middleware (checked against 06-rbac §5.18 on every request); hiding a link in
| a view is never the control.
|
| Routes that return a list carry ->defaults('lists', true); the pagination registry test (spec 04)
| checks each one paginates.
|
| Rate limits (spec 04): POST /admin/login -> lockout + throttle:admin-login
| (per account + per IP, no back-office exemption); every authenticated route ->
| throttle:auth-ceiling.
*/

Route::prefix('admin')->name('admin.')->middleware(UseAdminGuard::class)->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->middleware(['lockout:admin-login', 'throttle:admin-login'])->name('login.store');
    });

    Route::middleware(['auth:admin', EnsureActiveStaff::class, RequirePasswordChanged::class, 'throttle:auth-ceiling'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('change-password', [AuthController::class, 'editPassword'])->name('password.edit');
        Route::post('change-password', [AuthController::class, 'updatePassword'])->name('password.update');

        Route::get('/', DashboardController::class)->name('dashboard');
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::get('permissions', PermissionCatalogueController::class)->name('permissions');

        // The Manager list is Admin-only through user.manager.create (06-rbac has no separate view row).
        Route::get('managers', [ManagerController::class, 'index'])->middleware('can:user.manager.create')->defaults('lists', true)->name('managers.index');
        Route::get('managers/create', [ManagerController::class, 'create'])->middleware('can:user.manager.create')->name('managers.create');
        Route::post('managers', [ManagerController::class, 'store'])->middleware('can:user.manager.create')->name('managers.store');
        Route::get('managers/{manager}', [ManagerController::class, 'show'])->middleware('can:user.manager.update')->name('managers.show');
        Route::patch('managers/{manager}', [ManagerController::class, 'update'])->middleware('can:user.manager.update')->name('managers.update');
        Route::post('managers/{manager}/deactivate', [ManagerController::class, 'deactivate'])->middleware('can:user.manager.update')->name('managers.deactivate');
        Route::post('managers/{manager}/reactivate', [ManagerController::class, 'reactivate'])->middleware('can:user.manager.update')->name('managers.reactivate');
        Route::delete('managers/{manager}', [ManagerController::class, 'destroy'])->middleware('can:user.manager.delete')->name('managers.destroy');
        Route::put('managers/{manager}/permissions', [ManagerController::class, 'setPermissions'])->middleware('can:permission.assign')->name('managers.permissions');

        // Catalogue (spec 05, 06-rbac §5.18). Price, visibility and stock are separate routes with their
        // own permission: a Manager holding only product.update cannot change any of them.
        Route::get('catalogue/categories', [CategoryController::class, 'index'])->middleware('can:category.manage')->defaults('lists', true)->name('catalogue.categories.index');
        Route::post('catalogue/categories', [CategoryController::class, 'store'])->middleware('can:category.manage')->name('catalogue.categories.store');
        Route::patch('catalogue/categories/{category}', [CategoryController::class, 'update'])->middleware('can:category.manage')->whereUuid('category')->name('catalogue.categories.update');
        Route::delete('catalogue/categories/{category}', [CategoryController::class, 'destroy'])->middleware('can:category.manage')->whereUuid('category')->name('catalogue.categories.destroy');

        Route::get('catalogue/attributes', [AttributeController::class, 'index'])->middleware('can:product.attribute.manage')->defaults('lists', true)->name('catalogue.attributes.index');
        Route::post('catalogue/attributes', [AttributeController::class, 'store'])->middleware('can:product.attribute.manage')->name('catalogue.attributes.store');
        Route::post('catalogue/attributes/{attribute}/values', [AttributeController::class, 'storeValue'])->middleware('can:product.attribute.manage')->whereUuid('attribute')->name('catalogue.attributes.values.store');
        Route::delete('catalogue/attributes/{attribute}/values/{value}', [AttributeController::class, 'destroyValue'])->middleware('can:product.attribute.manage')->whereUuid(['attribute', 'value'])->name('catalogue.attributes.values.destroy');

        // The matrix has no "Product View" row, so listing and opening a product is gated on product.update.
        Route::get('catalogue/products', [ProductController::class, 'index'])->middleware('can:product.update')->defaults('lists', true)->name('catalogue.products.index');
        Route::get('catalogue/products/create', [ProductController::class, 'create'])->middleware('can:product.create')->name('catalogue.products.create');
        Route::post('catalogue/products', [ProductController::class, 'store'])->middleware('can:product.create')->name('catalogue.products.store');
        Route::get('catalogue/products/{product}', [ProductController::class, 'show'])->middleware('can:product.update')->whereUuid('product')->name('catalogue.products.show');
        Route::patch('catalogue/products/{product}', [ProductController::class, 'update'])->middleware('can:product.update')->whereUuid('product')->name('catalogue.products.update');
        Route::delete('catalogue/products/{product}', [ProductController::class, 'destroy'])->middleware('can:product.delete')->whereUuid('product')->name('catalogue.products.destroy');
        Route::patch('catalogue/products/{product}/price', [ProductController::class, 'updatePrice'])->middleware('can:product.price.manage')->whereUuid('product')->name('catalogue.products.price');
        Route::patch('catalogue/products/{product}/visibility', [ProductController::class, 'updateVisibility'])->middleware('can:product.visibility.manage')->whereUuid('product')->name('catalogue.products.visibility');
        Route::post('catalogue/products/{product}/variants', [VariantController::class, 'store'])->middleware('can:product.variant.manage')->whereUuid('product')->name('catalogue.variants.store');
        Route::patch('catalogue/variants/{variant}', [VariantController::class, 'update'])->middleware('can:product.variant.manage')->whereUuid('variant')->name('catalogue.variants.update');
        Route::delete('catalogue/variants/{variant}', [VariantController::class, 'destroy'])->middleware('can:product.variant.manage')->whereUuid('variant')->name('catalogue.variants.destroy');
        Route::patch('catalogue/variants/{variant}/stock', [VariantController::class, 'updateStock'])->middleware('can:inventory.manage')->whereUuid('variant')->name('catalogue.variants.stock');

        // Images (spec 06). Upload routes get their own body limit via frabrilike.request.large_body_paths.
        Route::get('catalogue/products/{product}/images', [ProductImageController::class, 'index'])->middleware('can:product.update')->name('catalogue.products.images.manage');
        Route::post('catalogue/products/{product}/images', [ProductImageController::class, 'store'])->middleware('can:product.image.manage')->name('catalogue.products.images.store');
        Route::patch('catalogue/products/{product}/images/order', [ProductImageController::class, 'reorder'])->middleware('can:product.image.manage')->name('catalogue.products.images.reorder');
        Route::patch('catalogue/images/{image}', [ProductImageController::class, 'update'])->middleware('can:product.image.manage')->name('catalogue.images.update');
        Route::post('catalogue/images/{image}/primary', [ProductImageController::class, 'primary'])->middleware('can:product.image.manage')->name('catalogue.images.primary');
        Route::delete('catalogue/images/{image}', [ProductImageController::class, 'destroy'])->middleware('can:product.image.manage')->name('catalogue.images.destroy');
        Route::post('catalogue/categories/{category}/image', [CategoryImageController::class, 'store'])->middleware('can:category.manage')->name('catalogue.categories.image.store');
        Route::delete('catalogue/categories/{category}/image', [CategoryImageController::class, 'destroy'])->middleware('can:category.manage')->name('catalogue.categories.image.destroy');

        // Marketing / Discounts / Coupons (spec 10, 10-coupon §8.18, 06-rbac §5.18). Activate/deactivate has its own
        // permission, so it is its own route: coupon.update alone cannot change a coupon's live status.
        Route::get('marketing/coupons', [CouponController::class, 'index'])->middleware('can:coupon.view')->defaults('lists', true)->name('coupons.index');
        Route::get('marketing/coupons/create', [CouponController::class, 'create'])->middleware('can:coupon.create')->name('coupons.create');
        Route::post('marketing/coupons', [CouponController::class, 'store'])->middleware('can:coupon.create')->name('coupons.store');
        Route::get('marketing/coupons/{coupon}', [CouponController::class, 'show'])->middleware('can:coupon.view')->whereUuid('coupon')->name('coupons.show');
        Route::patch('marketing/coupons/{coupon}', [CouponController::class, 'update'])->middleware('can:coupon.update')->whereUuid('coupon')->name('coupons.update');
        Route::post('marketing/coupons/{coupon}/status', [CouponController::class, 'status'])->middleware('can:coupon.status')->whereUuid('coupon')->name('coupons.status');
        Route::delete('marketing/coupons/{coupon}', [CouponController::class, 'destroy'])->middleware('can:coupon.delete')->whereUuid('coupon')->name('coupons.destroy');
        Route::get('marketing/coupons/{coupon}/usages', [CouponController::class, 'usages'])->middleware('can:coupon.usage.view')->defaults('lists', true)->whereUuid('coupon')->name('coupons.usages');

        // Settings / Shipping (spec 21). Every route is system.configure (Admin only by default): what customers are
        // charged for delivery. There is no delete route: a rate is superseded by a newer one, never changed or removed.
        Route::get('settings/shipping', [ShippingController::class, 'index'])->middleware('can:system.configure')->defaults('lists', true)->name('shipping.index');
        Route::get('settings/shipping/zones/create', [ShippingController::class, 'create'])->middleware('can:system.configure')->name('shipping.create');
        Route::post('settings/shipping/zones', [ShippingController::class, 'store'])->middleware('can:system.configure')->name('shipping.store');
        Route::get('settings/shipping/zones/{zone}', [ShippingController::class, 'show'])->middleware('can:system.configure')->defaults('lists', true)->whereUuid('zone')->name('shipping.show');
        Route::patch('settings/shipping/zones/{zone}', [ShippingController::class, 'update'])->middleware('can:system.configure')->whereUuid('zone')->name('shipping.update');
        Route::post('settings/shipping/zones/{zone}/make-default', [ShippingController::class, 'makeDefault'])->middleware('can:system.configure')->whereUuid('zone')->name('shipping.default');
        Route::post('settings/shipping/zones/{zone}/rates', [ShippingController::class, 'storeRate'])->middleware('can:system.configure')->whereUuid('zone')->name('shipping.rates.store');
        Route::post('settings/shipping/unmatched', [ShippingController::class, 'assignDistrict'])->middleware('can:system.configure')->name('shipping.unmatched.assign');

        // Settings / Meta Tracking (spec 18, 08-analytics-meta 6.7). The client's own Pixel ID and Conversions API token.
        // system.configure is Admin only by default; the token is write-only and never shown again.
        Route::get('settings/meta-tracking', [MetaPixelController::class, 'index'])->middleware('can:system.configure')->name('meta-tracking.page');
        Route::post('settings/meta-tracking', [MetaPixelController::class, 'store'])->middleware('can:system.configure')->name('meta-tracking.store');
        Route::patch('settings/meta-tracking/{pixel}', [MetaPixelController::class, 'update'])->middleware('can:system.configure')->whereUuid('pixel')->name('meta-tracking.update');
        Route::delete('settings/meta-tracking/{pixel}', [MetaPixelController::class, 'destroy'])->middleware('can:system.configure')->whereUuid('pixel')->name('meta-tracking.destroy');
        Route::post('settings/meta-tracking/{pixel}/test-event', [MetaPixelController::class, 'testEvent'])->middleware('can:system.configure')->whereUuid('pixel')->name('meta-tracking.test');

        // Orders and customers (spec 13, 05-admin-operations 5.2 to 5.7). Every action has its own permission row in
        // 06-rbac 5.18 and goes through the order state machine (spec 12); no route here writes a status itself.
        Route::get('dashboard/summary', [DashboardController::class, 'summary'])->middleware('can:dashboard.view')->name('dashboard.summary');

        // Reports (spec 20, 05-admin-operations 5.9). Every route is analytics.view (Assigned for a Manager, 06-rbac 5.18);
        // the dashboard counters above stay on dashboard.view. All read-only; every range is required and capped, and
        // list-shaped reports paginate. The pages and the JSON endpoints call the same ReportService, and a CSV export is
        // built by the queue, never inside a request.
        Route::prefix('reports')->name('reports.')->middleware([NoStore::class, 'can:analytics.view'])->group(function () {
            Route::redirect('/', '/admin/reports/sales')->name('home');
            Route::get('sales', [ReportPageController::class, 'sales'])->name('sales');
            Route::get('orders', [ReportPageController::class, 'orders'])->name('orders');
            Route::get('payments', [ReportPageController::class, 'payments'])->name('payments');
            Route::get('products', [ReportPageController::class, 'products'])->name('products');
            Route::get('customers', [ReportPageController::class, 'customers'])->name('customers');
            Route::get('shipments', [ReportPageController::class, 'shipments'])->name('shipments');
            Route::get('coupons', [ReportPageController::class, 'coupons'])->name('coupons');

            Route::get('config', [ReportController::class, 'config'])->name('config');
            Route::get('sales/summary', [ReportController::class, 'salesSummary'])->name('api.sales.summary');
            Route::get('sales/trend', [ReportController::class, 'salesTrend'])->name('api.sales.trend');
            Route::get('sales/by-product', [ReportController::class, 'salesByProduct'])->defaults('lists', true)->name('api.sales.by-product');
            Route::get('sales/by-category', [ReportController::class, 'salesByCategory'])->defaults('lists', true)->name('api.sales.by-category');
            Route::get('orders/summary', [ReportController::class, 'ordersSummary'])->name('api.orders.summary');
            Route::get('payments/summary', [ReportController::class, 'paymentsSummary'])->name('api.payments.summary');
            Route::get('products/performance', [ReportController::class, 'productsPerformance'])->defaults('lists', true)->name('api.products.performance');
            Route::get('products/stock', [ReportController::class, 'productsStock'])->defaults('lists', true)->name('api.products.stock');
            Route::get('customers/summary', [ReportController::class, 'customersSummary'])->name('api.customers.summary');
            Route::get('shipments/summary', [ReportController::class, 'shipmentsSummary'])->name('api.shipments.summary');
            Route::get('coupons/summary', [ReportController::class, 'couponsSummary'])->name('api.coupons.summary');

            Route::post('exports', [ReportController::class, 'createExport'])->name('exports.store');
            Route::get('exports/{id}', [ReportController::class, 'showExport'])->whereUuid('id')->name('exports.show');
            Route::get('exports/{id}/download', [ReportController::class, 'downloadExport'])->whereUuid('id')->middleware('signed')->name('exports.download');
        });

        Route::prefix('orders')->name('orders.')->where(['orderNumber' => '[A-Za-z0-9-]+'])->group(function () {
            Route::get('/', [OrderController::class, 'index'])->middleware('can:order.view')->defaults('lists', true)->name('index');
            Route::get('{orderNumber}', [OrderController::class, 'show'])->middleware('can:order.view')->name('show');
            Route::get('{orderNumber}/history', [OrderController::class, 'history'])->middleware('can:order.view')->name('history');
            Route::get('{orderNumber}/payment', [OrderController::class, 'payment'])->middleware('can:payment.view')->name('payment');
            Route::get('{orderNumber}/payment/proof', [OrderController::class, 'proof'])->middleware('can:payment.view')->name('payment.proof');
            Route::post('{orderNumber}/payment/verify', [OrderController::class, 'verifyPayment'])->middleware('can:payment.verify')->name('payment.verify');
            Route::post('{orderNumber}/payment/reject', [OrderController::class, 'rejectPayment'])->middleware('can:payment.reject')->name('payment.reject');
            Route::post('{orderNumber}/payment/collection', [OrderController::class, 'collection'])->middleware('can:order.update')->name('payment.collection');
            Route::post('{orderNumber}/confirm', [OrderController::class, 'confirm'])->middleware('can:order.confirm')->name('confirm');
            Route::post('{orderNumber}/cod-confirm', [OrderController::class, 'codConfirm'])->middleware('can:order.cod.confirm')->name('cod-confirm');
            Route::post('{orderNumber}/processing', [OrderController::class, 'processing'])->middleware('can:order.update')->name('processing');
            Route::post('{orderNumber}/cancel', [OrderController::class, 'cancel'])->middleware('can:order.cancel')->name('cancel');
            Route::patch('{orderNumber}', [OrderController::class, 'update'])->middleware('can:order.update')->name('update');

            // Customer risk check (spec 16, 09-fraud-risk-check §7). GET is the cache and never calls the provider.
            Route::get('{orderNumber}/risk-check', [RiskCheckController::class, 'show'])->middleware('can:customer.risk.check')->name('risk-check.show');
            Route::post('{orderNumber}/risk-check', [RiskCheckController::class, 'store'])->middleware(['can:customer.risk.check', 'throttle:risk-check'])->name('risk-check.store');

            // Courier shipment (spec 14, 04-courier 4.1 to 4.5 and 4.11). Create and change-courier need the shipment
            // permission AND courier.select, because choosing the courier is part of the request. Every action goes
            // through ShipmentService and the order state machine; no route here writes a status.
            Route::get('{orderNumber}/shipment', [ShipmentController::class, 'show'])->middleware('can:shipment.view')->name('shipment.show');
            Route::get('{orderNumber}/shipment/requests', [ShipmentController::class, 'requests'])->middleware('can:shipment.view')->defaults('lists', true)->name('shipment.requests');
            Route::post('{orderNumber}/shipment', [ShipmentController::class, 'store'])->middleware(['can:shipment.create', 'can:courier.select'])->name('shipment.store');
            Route::post('{orderNumber}/shipment/retry', [ShipmentController::class, 'retry'])->middleware('can:shipment.retry')->name('shipment.retry');
            Route::post('{orderNumber}/shipment/change-courier', [ShipmentController::class, 'changeCourier'])->middleware(['can:shipment.courier.change', 'can:courier.select'])->name('shipment.change-courier');
            Route::post('{orderNumber}/shipment/link', [ShipmentController::class, 'link'])->middleware('can:shipment.retry')->name('shipment.link');
            Route::post('{orderNumber}/shipment/mark-shipped', [ShipmentController::class, 'markShipped'])->middleware('can:shipment.create')->name('shipment.mark-shipped');
        });

        // Couriers (spec 14). courier.select picks one per order; courier.manage reconfigures a provider (06-rbac 5.16).
        Route::get('couriers', [ShipmentController::class, 'couriers'])->middleware('can:courier.select')->name('couriers.options');
        Route::get('courier-config', [CourierConfigController::class, 'index'])->middleware('can:courier.manage')->name('courier-config.list');
        Route::patch('courier-config/{code}', [CourierConfigController::class, 'update'])->middleware('can:courier.manage')->name('courier-config.update');
        Route::get('settings/couriers', [CourierConfigController::class, 'page'])->middleware('can:courier.manage')->name('couriers.settings');

        Route::get('customers', [CustomerController::class, 'index'])->middleware('can:customer.view')->defaults('lists', true)->name('customers.index');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->middleware('can:customer.view')->whereUuid('customer')->name('customers.show');
        Route::get('customers/{customer}/orders', [CustomerController::class, 'orders'])->middleware('can:customer.view')->defaults('lists', true)->whereUuid('customer')->name('customers.orders');
        Route::patch('customers/{customer}', [CustomerController::class, 'update'])->middleware('can:customer.update')->whereUuid('customer')->name('customers.update');

        // Homepage CMS (spec 17, 13-homepage-cms 13.12 to 13.14). One existing key, cms.manage, covers every route:
        // view, create, edit, publish, reorder, delete, attach and preview. No new permission key. The preview is
        // its own authenticated route and never a flag on the public page. The /content/* routes are the pages; the
        // /homepage/* and /campaigns/* routes are the actions and their JSON.
        Route::middleware('can:cms.manage')->group(function () {
            Route::get('content/homepage', [HomepageSectionController::class, 'index'])->defaults('lists', true)->name('content.homepage.index');
            Route::get('content/homepage/create', [HomepageSectionController::class, 'create'])->name('content.homepage.create');
            Route::get('content/homepage/preview', [HomepageSupportController::class, 'preview'])->name('content.homepage.preview');
            Route::get('content/homepage/{section}', [HomepageSectionController::class, 'edit'])->whereUuid('section')->name('content.homepage.edit');
            Route::get('content/campaigns', [CampaignController::class, 'index'])->defaults('lists', true)->name('content.campaigns.index');
            Route::get('content/campaigns/create', [CampaignController::class, 'create'])->name('content.campaigns.create');
            Route::get('content/campaigns/{campaign}', [CampaignController::class, 'edit'])->whereUuid('campaign')->name('content.campaigns.edit');

            Route::get('homepage/sections', [HomepageSectionController::class, 'index'])->defaults('lists', true)->name('homepage.sections.index');
            Route::post('homepage/sections', [HomepageSectionController::class, 'store'])->name('homepage.sections.store');
            Route::post('homepage/sections/reorder', [HomepageSectionController::class, 'reorder'])->name('homepage.sections.reorder');
            Route::get('homepage/sections/{section}', [HomepageSectionController::class, 'show'])->whereUuid('section')->name('homepage.sections.show');
            Route::patch('homepage/sections/{section}', [HomepageSectionController::class, 'update'])->whereUuid('section')->name('homepage.sections.update');
            Route::delete('homepage/sections/{section}', [HomepageSectionController::class, 'destroy'])->whereUuid('section')->name('homepage.sections.destroy');
            Route::get('homepage/sections/{section}/products', [HomepageSectionController::class, 'products'])->whereUuid('section')->name('homepage.sections.products');
            Route::put('homepage/sections/{section}/products', [HomepageSectionController::class, 'syncProducts'])->whereUuid('section')->name('homepage.sections.products.sync');
            Route::get('homepage/sections/{section}/categories', [HomepageSectionController::class, 'categories'])->whereUuid('section')->name('homepage.sections.categories');
            Route::put('homepage/sections/{section}/categories', [HomepageSectionController::class, 'syncCategories'])->whereUuid('section')->name('homepage.sections.categories.sync');

            Route::get('campaigns', [CampaignController::class, 'index'])->defaults('lists', true)->name('campaigns.index');
            Route::post('campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
            Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])->whereUuid('campaign')->name('campaigns.show');
            Route::patch('campaigns/{campaign}', [CampaignController::class, 'update'])->whereUuid('campaign')->name('campaigns.update');
            Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])->whereUuid('campaign')->name('campaigns.destroy');
            Route::get('campaigns/{campaign}/products', [CampaignController::class, 'products'])->whereUuid('campaign')->name('campaigns.products');
            Route::put('campaigns/{campaign}/products', [CampaignController::class, 'syncProducts'])->whereUuid('campaign')->name('campaigns.products.sync');
            Route::get('campaigns/{campaign}/categories', [CampaignController::class, 'categories'])->whereUuid('campaign')->name('campaigns.categories');
            Route::put('campaigns/{campaign}/categories', [CampaignController::class, 'syncCategories'])->whereUuid('campaign')->name('campaigns.categories.sync');

            Route::post('homepage/images', [HomepageSupportController::class, 'image'])->name('homepage.images.store');
            Route::get('cms/lookups/products', [HomepageSupportController::class, 'productLookup'])->defaults('lists', true)->name('cms.lookups.products');
            Route::get('cms/lookups/categories', [HomepageSupportController::class, 'categoryLookup'])->defaults('lists', true)->name('cms.lookups.categories');
        });

        // Private files: the permission depends on the file's owner, so it is checked inside the controller.
        Route::get('storage/private/{objectId}/url', PrivateFileUrlController::class)->whereUuid('objectId')->name('storage.private.url');

        Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('can:audit.view')->defaults('lists', true)->name('audit-logs.index');
    });
});
