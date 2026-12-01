<?php

use App\Http\Controllers\Api\AnalyticsEventController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ShippingController;
use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\Storefront\AccountController;
use App\Http\Controllers\Storefront\AccountOrdersController;
use App\Http\Controllers\Storefront\AuthController;
use App\Http\Controllers\Storefront\CartPageController;
use App\Http\Controllers\Storefront\CatalogueController;
use App\Http\Controllers\Storefront\CheckoutController;
use App\Http\Controllers\Storefront\HomeController;
use App\Http\Controllers\Storefront\OrderLookupController;
use App\Http\Controllers\Storefront\ProductController;
use App\Http\Controllers\Storefront\RobotsController;
use App\Http\Controllers\Storefront\SitemapController;
use App\Http\Controllers\Storefront\TrackOrderController;
use App\Http\Controllers\Storefront\WishlistController;
use App\Http\Middleware\LimitCouponGuessing;
use Illuminate\Support\Facades\Route;

/*
| Storefront and customer-account pages (web group: session, CSRF).
| Back-office pages go in routes/admin.php (spec 03).
*/

Route::get('/', HomeController::class)->middleware('cache.header:browser')->name('home');

// Public catalogue (spec 07). No account needed; every page reads through PublicProductService.
Route::middleware('cache.header:browser')->name('storefront.')->group(function () {
    Route::get('products', [CatalogueController::class, 'products'])->name('products');
    Route::get('category/{slug}', [CatalogueController::class, 'category'])->where('slug', '[a-z0-9-]+')->name('category');
    Route::get('product/{slug}', [ProductController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('product');
    Route::get('search', [CatalogueController::class, 'search'])->name('search');
});
Route::get('sitemap.xml', SitemapController::class)->middleware('cache.header:shared')->name('sitemap');
Route::get('robots.txt', RobotsController::class)->middleware('cache.header:shared')->name('robots');

/*
| Cart (spec 09). Unauthenticated by design: guests shop too (02-customer 2.9.1). They live in the web group
| (session, CSRF on every write). No route takes a cart id; the cart comes from the session or the cart_token
| cookie. /api/cart is JSON for Alpine.js; /cart/... are the same actions as plain form posts that redirect
| back. The global public-ceiling limiter already covers them (spec 04).
*/
Route::get('cart', [CartPageController::class, 'show'])->name('cart');
Route::prefix('api/cart')->name('api.cart.')->group(function () {
    Route::get('/', [CartController::class, 'show'])->name('show');
    Route::post('items', [CartController::class, 'add'])->name('items.add');
    Route::patch('items/{variantId}', [CartController::class, 'update'])->whereUuid('variantId')->name('items.update');
    Route::delete('items/{variantId}', [CartController::class, 'remove'])->whereUuid('variantId')->name('items.remove');
    Route::delete('/', [CartController::class, 'clear'])->name('clear');
});
Route::prefix('cart')->name('cart.')->group(function () {
    Route::post('items', [CartController::class, 'add'])->name('items.add');
    Route::patch('items/{variantId}', [CartController::class, 'update'])->whereUuid('variantId')->name('items.update');
    Route::delete('items/{variantId}', [CartController::class, 'remove'])->whereUuid('variantId')->name('items.remove');
    Route::delete('/', [CartController::class, 'clear'])->name('clear');
});

/*
| Coupons (spec 10). Public: guests apply coupons too (10-coupon §8.1). The validate route is a preview that writes
| nothing; the cart routes keep only the applied code string. All three take a code and nothing else, and share the
| coupon-validate limiter (per visitor and per IP) against code guessing (§8.28).
*/
Route::post('api/coupons/validate', [CouponController::class, 'validate'])->middleware('throttle:coupon-validate')->name('api.coupons.validate');
Route::middleware('throttle:coupon-validate')->group(function () {
    Route::post('api/cart/coupon', [CouponController::class, 'apply'])->name('api.cart.coupon.apply');
    Route::post('cart/coupon', [CouponController::class, 'apply'])->name('cart.coupon.apply');
});
Route::delete('api/cart/coupon', [CouponController::class, 'remove'])->name('api.cart.coupon.remove');
Route::delete('cart/coupon', [CouponController::class, 'remove'])->name('cart.coupon.remove');

/*
| Shipping (spec 21). Public and advisory: the quote and the checkout preview are computed by the server from the
| server-side cart, and createOrder() recomputes at order time. Both sit under the global public-ceiling limiter.
| A coupon code on the preview also meets the coupon-validate limiter (LimitCouponGuessing).
*/
// Browser-initiated Meta events (spec 18): same event_id as the Pixel copy, queued, always 202. Purchase is refused here.
Route::post('api/analytics/event', AnalyticsEventController::class)->name('api.analytics.event');

Route::get('api/shipping/quote', [ShippingController::class, 'quote'])->name('api.shipping.quote');
Route::post('api/checkout/validate', [ShippingController::class, 'validateCheckout'])->middleware(LimitCouponGuessing::class)->name('api.checkout.validate');

/*
| Checkout (spec 11). Guest checkout is the default path: nothing here requires or even suggests an account
| (02-customer 2). The pages are server-rendered; the JSON routes are what the page calls. Order creation and the
| payment submission carry no price, total or status. The confirmation page opens only for the browser that placed
| the order. The payment submission is proved by order number plus phone and has its own small limiter.
*/
Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout');
Route::get('checkout/confirmation/{orderNumber}', [CheckoutController::class, 'confirmation'])->where('orderNumber', '[A-Za-z0-9-]{6,40}')->name('checkout.confirmation');
Route::get('api/checkout/config', [OrderController::class, 'config'])->name('api.checkout.config');
Route::post('api/orders', [OrderController::class, 'store'])->name('api.orders.store');
Route::post('api/orders/{orderNumber}/payment-submission', [OrderController::class, 'submitPayment'])->where('orderNumber', '[A-Za-z0-9-]{6,40}')->middleware('throttle:payment-submission')->name('api.orders.payment');

/*
| Track Order and the guest order lookup (spec 15). Two features, never merged (04-courier 4.14.1): different identifiers
| (the courier's tracking id vs the store Order Number + phone), different limiters, different pages. Both are public by
| design: no session check, no login redirect. Lookups are POST so identifiers never reach a URL, and the result renders
| in the response itself. The prefill route is for a signed-in customer's own order and stores the id in the session once.
*/
Route::name('storefront.')->group(function () {
    Route::get('track-order', [TrackOrderController::class, 'show'])->name('track-order');
    Route::post('track-order', [TrackOrderController::class, 'lookup'])->middleware('throttle:track-order')->name('track-order.lookup');
    Route::post('track-order/prefill', [TrackOrderController::class, 'prefill'])->middleware(['auth:customer', 'throttle:auth-ceiling'])->name('track-order.prefill');
    Route::get('orders/lookup', [OrderLookupController::class, 'show'])->name('order-lookup');
    Route::post('orders/lookup', [OrderLookupController::class, 'lookup'])->middleware(['lockout:guest-order-lookup', 'throttle:guest-order-lookup'])->name('order-lookup.lookup');
});

// Private files (payment screenshots, spec 06): only through a signed, expiring link.
Route::get('files/private/{objectId}', PrivateFileController::class)->whereUuid('objectId')->middleware('signed')->name('files.private');

/*
| Customer accounts (spec 08). Optional: reached from the profile icon only; checkout never links here.
| `customer` guard, separate from `admin` (02-customer 2.4). Limiters per 11-security 11.3.
*/
Route::prefix('auth')->name('auth.')->group(function () {
    Route::middleware('guest:customer')->group(function () {
        Route::get('register', [AuthController::class, 'showRegister'])->name('register');
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:registration')->name('register.store');
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->middleware(['lockout:customer-login', 'throttle:customer-login'])->name('login.store');

        Route::get('forgot-password', [AuthController::class, 'showForgot'])->name('forgot');
        Route::post('forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:otp-request')->name('forgot.store');
        Route::get('verify-otp', [AuthController::class, 'showVerify'])->name('otp');
        Route::post('verify-otp', [AuthController::class, 'verify'])->middleware('throttle:otp-verify')->name('otp.store');
        Route::get('reset-password', [AuthController::class, 'showReset'])->name('reset');
        Route::post('reset-password', [AuthController::class, 'reset'])->middleware('throttle:otp-verify')->name('reset.store');

        Route::get('claim', [AuthController::class, 'showClaim'])->name('claim');
        Route::post('claim', [AuthController::class, 'claim'])->middleware('throttle:otp-verify')->name('claim.store');
    });

    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:customer')->name('logout');
});

// A token-bearing link from the confirmation email; works signed in or out.
// The old Next.js site e-mailed /account/verify-email?token=...; links already in inboxes keep working.
Route::get('account/verify-email', [AccountController::class, 'legacyVerifyEmail'])->middleware('throttle:public-ceiling')->name('account.email.verify.legacy');
Route::get('account/verify-email/{token}', [AccountController::class, 'verifyEmail'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-ceiling')->name('account.email.verify');

Route::prefix('account')->name('account.')->middleware(['auth:customer', 'throttle:auth-ceiling'])->group(function () {
    Route::get('/', [AccountController::class, 'home'])->name('home');
    Route::get('me', [AccountController::class, 'me'])->name('me');
    Route::get('profile', [AccountController::class, 'showProfile'])->name('profile');
    Route::get('addresses', [AccountController::class, 'addresses'])->name('addresses');
    Route::patch('profile', [AccountController::class, 'updateName'])->name('profile.update');
    Route::put('addresses', [AccountController::class, 'updateAddress'])->name('addresses.update');
    Route::get('change-password', [AccountController::class, 'showPassword'])->name('password.edit');
    Route::post('change-password', [AccountController::class, 'updatePassword'])->name('password.update');
    Route::get('phone', [AccountController::class, 'showPhone'])->name('phone');
    Route::post('phone-change/request', [AccountController::class, 'requestPhoneChange'])->middleware('throttle:otp-request')->name('phone.request');
    Route::post('phone-change/confirm', [AccountController::class, 'confirmPhoneChange'])->middleware('throttle:otp-verify')->name('phone.confirm');
    Route::get('email', [AccountController::class, 'showEmail'])->name('email');
    Route::post('email-change/request', [AccountController::class, 'requestEmailChange'])->middleware('throttle:otp-request')->name('email.request');
    Route::get('orders', [AccountOrdersController::class, 'index'])->name('orders');
    Route::get('orders/{orderNumber}', [AccountOrdersController::class, 'show'])->where('orderNumber', '[A-Za-z0-9-]{6,40}')->name('orders.show');

    // Wishlist (spec 09): registered customers only. A signed-out tap is sent to sign in and returned.
    Route::get('wishlist', [WishlistController::class, 'index'])->name('wishlist');
    Route::post('wishlist', [WishlistController::class, 'store'])->name('wishlist.store');
    Route::delete('wishlist/{slug}', [WishlistController::class, 'destroy'])->where('slug', '[a-z0-9-]+')->name('wishlist.destroy');
});
