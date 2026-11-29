<?php

use App\Http\Controllers\Api\CatalogueController;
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
