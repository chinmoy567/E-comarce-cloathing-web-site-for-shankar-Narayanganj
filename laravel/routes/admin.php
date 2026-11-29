<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CategoryImageController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ManagerController;
use App\Http\Controllers\Admin\PermissionCatalogueController;
use App\Http\Controllers\Admin\PrivateFileUrlController;
use App\Http\Controllers\Admin\ProductImageController;
use App\Http\Middleware\EnsureActiveStaff;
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

        // Images (spec 06). Upload routes get their own body limit via frabrilike.request.large_body_paths.
        Route::get('catalogue/products/{product}/images', [ProductImageController::class, 'index'])->middleware('can:product.update')->name('catalogue.products.images.manage');
        Route::post('catalogue/products/{product}/images', [ProductImageController::class, 'store'])->middleware('can:product.image.manage')->name('catalogue.products.images.store');
        Route::patch('catalogue/products/{product}/images/order', [ProductImageController::class, 'reorder'])->middleware('can:product.image.manage')->name('catalogue.products.images.reorder');
        Route::patch('catalogue/images/{image}', [ProductImageController::class, 'update'])->middleware('can:product.image.manage')->name('catalogue.images.update');
        Route::post('catalogue/images/{image}/primary', [ProductImageController::class, 'primary'])->middleware('can:product.image.manage')->name('catalogue.images.primary');
        Route::delete('catalogue/images/{image}', [ProductImageController::class, 'destroy'])->middleware('can:product.image.manage')->name('catalogue.images.destroy');
        Route::post('catalogue/categories/{category}/image', [CategoryImageController::class, 'store'])->middleware('can:category.manage')->name('catalogue.categories.image.store');
        Route::delete('catalogue/categories/{category}/image', [CategoryImageController::class, 'destroy'])->middleware('can:category.manage')->name('catalogue.categories.image.destroy');

        // Private files: the permission depends on the file's owner, so it is checked inside the controller.
        Route::get('storage/private/{objectId}/url', PrivateFileUrlController::class)->whereUuid('objectId')->name('storage.private.url');

        Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('can:audit.view')->defaults('lists', true)->name('audit-logs.index');
    });
});
