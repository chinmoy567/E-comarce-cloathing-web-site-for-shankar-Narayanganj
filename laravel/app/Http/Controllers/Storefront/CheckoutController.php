<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\AreaUnitType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WardUnitType;
use App\Exceptions\NotFound;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GeoDivision;
use App\Models\Order;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use App\Services\Coupons\CartCouponService;
use App\Services\Customers\ProfileCompleteness;
use App\Services\Orders\OrderPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The checkout page and the order confirmation page (spec 11). Both are server-rendered; the page calls the JSON
 * routes for the preview and to place the order. The server, not the page, decides every amount.
 */
final class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartService $carts,
        private readonly CartPricingService $pricing,
        private readonly CartCouponService $coupons,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $cart = $this->carts->resolve($request, create: false);
        $priced = $cart === null ? null : $this->pricing->view($cart->id);
        if ($priced === null || $priced['lines'] === []) {
            return redirect()->route('cart');
        }
        if ($priced['hasUnavailableLines']) {
            return redirect()->route('cart')->with('coupon_error', 'Some items cannot be ordered. Fix them to continue.');
        }

        $user = $request->user('customer');
        $customer = $user?->customer_id ? Customer::query()->find($user->customer_id) : null;
        if ($customer !== null && ! ProfileCompleteness::evaluate($customer)['complete']) {
            // 02-customer 2.3: the profile page names what is missing. The server re-checks at placement.
            return redirect()->route('account.profile');
        }

        $applied = $this->coupons->current($request);

        return response()->view('storefront.checkout.index', [
            'cart' => $priced,
            'customer' => $customer,
            'couponCode' => $applied['result']?->code,
            'geography' => GeoDivision::query()->with('districts:id,division_id,name')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($d) => ['name' => $d->name, 'districts' => $d->districts->pluck('name')->sort()->values()])->values(),
            'areaTypes' => AreaUnitType::cases(),
            'wardTypes' => WardUnitType::cases(),
            'codEnabled' => (bool) config('frabrilike.checkout.cod_enabled'),
            'bkashNumber' => trim((string) config('frabrilike.checkout.bkash_merchant_number')),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * The order number is not a credential (02-customer 2.9.7): this page opens for the browser session that just
     * placed the order (for a while), or for the signed-in customer who owns it. Anyone else gets the same 404 as
     * for an order that does not exist.
     */
    public function confirmation(Request $request, string $orderNumber): Response
    {
        $order = Order::query()->with('items')->where('order_number', strtoupper($orderNumber))->first();
        if ($order === null || ! $this->mayView($request, $order)) {
            throw new NotFound;
        }

        return response()->view('storefront.checkout.confirmation', [
            'order' => $order,
            'bkash' => $order->payment_method === PaymentMethod::BKASH ? OrderPresenter::bkash($order->total_amount) : null,
            'canSubmitPayment' => $order->payment_method === PaymentMethod::BKASH && in_array($order->payment_status, [PaymentStatus::PENDING_VERIFICATION, PaymentStatus::REJECTED], true),
            'hasTransactionId' => $order->bkash_transaction_id !== null,
            'hasProof' => $order->payment_proof_object_id !== null,
            'codMessage' => OrderPresenter::COD_MESSAGE,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function mayView(Request $request, Order $order): bool
    {
        $placedAt = $request->session()->get('checkout.placed.'.$order->id);
        if (is_int($placedAt) && now()->getTimestamp() - $placedAt <= (int) config('frabrilike.checkout.confirmation_minutes') * 60) {
            return true;
        }

        return $request->user('customer')?->customer_id === $order->customer_id;
    }
}
