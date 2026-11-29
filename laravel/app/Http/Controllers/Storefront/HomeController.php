<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\HealthService;
use Illuminate\View\View;

/** Placeholder home page until the storefront (spec 07) and homepage CMS (spec 17). */
class HomeController extends Controller
{
    public function __invoke(HealthService $health): View
    {
        return view('storefront.placeholder', ['health' => $health->check()]);
    }
}
