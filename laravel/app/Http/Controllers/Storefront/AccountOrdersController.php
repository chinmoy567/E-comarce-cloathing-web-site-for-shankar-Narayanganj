<?php

namespace App\Http\Controllers\Storefront;

use App\Exceptions\NotFound;
use App\Http\Controllers\Controller;
use App\Services\Orders\CustomerOrderService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in customer's order history (spec 15, 02-customer §2.6, 04-courier §4.14.5). Scoped by the SESSION's
 * customer_id, never by anything the client sends, and never by account_type: that is what makes claimed guest orders
 * (§2.9.8) appear without a data migration. Another customer's order number is the same 404 as one that does not exist.
 */
final class AccountOrdersController extends Controller
{
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly CustomerOrderService $orders) {}

    public function index(Request $request): Response
    {
        $orders = $this->orders->history($request->user('customer')->customer_id, (int) config('frabrilike.pagination.default_page_size', 20))
            ->withQueryString();

        return response()->view('storefront.account.orders.index', ['orders' => $orders])->header('Cache-Control', self::NO_STORE);
    }

    public function show(Request $request, string $orderNumber): Response
    {
        $order = $this->orders->detailFor($request->user('customer')->customer_id, $orderNumber) ?? throw new NotFound('We could not find that order.');

        return response()->view('storefront.account.orders.show', ['order' => $order])->header('Cache-Control', self::NO_STORE);
    }
}
