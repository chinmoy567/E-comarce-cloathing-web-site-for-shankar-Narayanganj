<?php

use App\Http\Controllers\Api\CatalogueController;
use App\Http\Controllers\Api\CourierWebhookController;
use App\Http\Controllers\Api\HomepageController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
| Stateless JSON endpoints (prefix /api). Rate limiters are mounted here by spec 04.
| Session-aware JSON used by Alpine.js lives in routes/web.php under /api so it
| keeps the session cookie and CSRF protection.
*/

Route::get('/health', HealthController::class)->name('api.health');

// Public, read-only catalogue JSON (spec 07): customer-safe arrays, briefly cacheable.
Route::prefix('catalogue')->middleware('cache.header:shared')->group(function () {
    Route::get('categories', [CatalogueController::class, 'categories'])->name('api.catalogue.categories');
    Route::get('products', [CatalogueController::class, 'products'])->name('api.catalogue.products');
});

// Public homepage JSON (spec 17): the same visible, resolved sections as the page. No parameters, no cookies.
Route::get('homepage', HomepageController::class)->middleware('cache.header:shared')->name('api.homepage');

// Courier status webhooks (spec 15). Stateless, outside the CSRF-protected web group; the provider's secret is the
// gate (verified before the body is parsed) and the global public-ceiling limiter bounds a flood (11-security 11.8).
Route::post('/webhooks/courier/{courierCode}', CourierWebhookController::class)
    ->where('courierCode', '[A-Za-z][A-Za-z0-9_]{1,31}')
    ->middleware('throttle:public-ceiling')
    ->name('api.webhooks.courier');
