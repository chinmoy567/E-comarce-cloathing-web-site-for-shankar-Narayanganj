<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\AdminOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * The back-office landing page. The counters are the "new order" notification of 05-admin-operations 5.2: they are
 * recomputed on every load, so there is no push channel to keep alive on shared hosting.
 */
final class DashboardController extends Controller
{
    public function __construct(private readonly AdminOrderService $orders) {}

    public function __invoke(Request $request): View
    {
        $user = $request->user('admin');

        return view('admin.dashboard', [
            'summary' => $user->can('dashboard.view') ? $this->orders->summary() : null,
            'recentOrders' => $user->can('order.view')
                ? Order::query()->orderByDesc('created_at')->limit(8)->get(['id', 'order_number', 'full_name', 'order_status', 'payment_status', 'payment_method', 'total_amount', 'created_at'])
                : collect(),
        ]);
    }

    /** GET /admin/dashboard/summary. An optional ISO `since` sets the "new orders" cut-off; a bad or future one is ignored. */
    public function summary(Request $request): JsonResponse
    {
        $since = null;
        if (is_string($request->query('since')) && strtotime($request->query('since')) !== false) {
            $parsed = Carbon::parse($request->query('since'));
            $since = $parsed->isFuture() ? null : $parsed->utc();
        }

        return ApiResponse::ok($this->orders->summary($since));
    }
}
