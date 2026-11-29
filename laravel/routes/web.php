<?php

use App\Http\Controllers\Storefront\HomeController;
use Illuminate\Support\Facades\Route;

/*
| Storefront and customer-account pages (web group: session, CSRF).
| Back-office pages go in routes/admin.php (spec 03).
*/

Route::get('/', HomeController::class)->name('home');
