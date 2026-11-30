<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Orders\CustomerOrderService;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * The guest order lookup (spec 15, 02-customer §2.9.5 to §2.9.7): Order Number AND phone, together. POST only, so the
 * pair never reaches a URL, a log line or a Referer header, and the result renders in the response itself. Every
 * failure, including malformed input, shows the one generic message: it must not say which field was wrong.
 */
final class OrderLookupController extends Controller
{
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly CustomerOrderService $orders) {}

    public function show(): Response
    {
        return response()->view('storefront.order-lookup')->header('Cache-Control', self::NO_STORE);
    }

    public function lookup(Request $request): Response
    {
        $number = $request->input('order_number');
        $phone = $request->input('phone_number');
        $order = null;
        $normalized = null;

        if (is_string($number) && is_string($phone) && mb_strlen($number) <= 40 && mb_strlen($phone) <= 32) {
            $order = $this->orders->guestLookup($number, $phone);
            if ($order !== null) {
                try {
                    $normalized = Phone::normalize($phone);
                } catch (Throwable) {
                    $order = null;
                }
            }
        }

        return response()->view('storefront.order-lookup', ['searched' => true, 'order' => $order, 'phone' => $normalized])
            ->header('Cache-Control', self::NO_STORE);
    }
}
