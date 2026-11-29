<?php

use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\Storefront\AccountController;
use App\Http\Controllers\Storefront\AuthController;
use App\Http\Controllers\Storefront\CatalogueController;
use App\Http\Controllers\Storefront\HomeController;
use App\Http\Controllers\Storefront\ProductController;
use App\Http\Controllers\Storefront\RobotsController;
use App\Http\Controllers\Storefront\SitemapController;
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
Route::get('account/verify-email/{token}', [AccountController::class, 'verifyEmail'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:public-ceiling')->name('account.email.verify');

Route::prefix('account')->name('account.')->middleware(['auth:customer', 'throttle:auth-ceiling'])->group(function () {
    Route::get('/', [AccountController::class, 'home'])->name('home');
    Route::get('me', [AccountController::class, 'me'])->name('me');
    Route::get('profile', [AccountController::class, 'showProfile'])->name('profile');
    Route::patch('profile', [AccountController::class, 'updateName'])->name('profile.update');
    Route::put('addresses', [AccountController::class, 'updateAddress'])->name('addresses.update');
    Route::get('change-password', [AccountController::class, 'showPassword'])->name('password.edit');
    Route::post('change-password', [AccountController::class, 'updatePassword'])->name('password.update');
    Route::get('phone', [AccountController::class, 'showPhone'])->name('phone');
    Route::post('phone-change/request', [AccountController::class, 'requestPhoneChange'])->middleware('throttle:otp-request')->name('phone.request');
    Route::post('phone-change/confirm', [AccountController::class, 'confirmPhoneChange'])->middleware('throttle:otp-verify')->name('phone.confirm');
    Route::get('email', [AccountController::class, 'showEmail'])->name('email');
    Route::post('email-change/request', [AccountController::class, 'requestEmailChange'])->middleware('throttle:otp-request')->name('email.request');
    Route::get('orders', [AccountController::class, 'orders'])->name('orders');
});
