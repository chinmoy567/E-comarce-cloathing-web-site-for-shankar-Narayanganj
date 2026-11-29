<?php

use App\Http\Controllers\PrivateFileController;
use App\Http\Controllers\Storefront\HomeController;
use Illuminate\Support\Facades\Route;

/*
| Storefront and customer-account pages (web group: session, CSRF).
| Back-office pages go in routes/admin.php (spec 03).
*/

Route::get('/', HomeController::class)->name('home');

// Private files (payment screenshots, spec 06): only through a signed, expiring link.
Route::get('files/private/{objectId}', PrivateFileController::class)->whereUuid('objectId')->middleware('signed')->name('files.private');
