<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
| Stateless JSON endpoints (prefix /api). Rate limiters are mounted here by spec 04.
| Session-aware JSON used by Alpine.js lives in routes/web.php under /api so it
| keeps the session cookie and CSRF protection.
*/

Route::get('/health', HealthController::class)->name('api.health');
