<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Fraud\CustomerRiskService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer risk check (spec 16, 09-fraud-risk-check §7). JSON for the Customer Risk panel on the order page. Both routes carry
 * can:customer.risk.check. GET reads the cache and never calls the provider; POST is the explicit fresh check.
 */
final class RiskCheckController extends Controller
{
    public function __construct(private readonly CustomerRiskService $risk) {}

    public function show(string $orderNumber): JsonResponse
    {
        return ApiResponse::ok($this->risk->get($orderNumber));
    }

    public function store(Request $request, string $orderNumber): JsonResponse
    {
        return ApiResponse::ok($this->risk->run($orderNumber, $request->user('admin')));
    }
}
