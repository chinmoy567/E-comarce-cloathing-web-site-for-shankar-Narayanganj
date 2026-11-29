<?php

namespace App\Http\Controllers;

use App\Services\HealthService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(HealthService $health): JsonResponse
    {
        return ApiResponse::ok($health->check());
    }
}
