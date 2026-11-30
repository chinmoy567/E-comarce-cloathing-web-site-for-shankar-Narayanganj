<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\ShipmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\TrackOrderRequest;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Courier\TrackOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The public Track Order page (spec 15, 04-courier §4.14). Distinct from the guest order lookup (§4.14.1): its own
 * route, limiter, request and result. Public by design: no session check and no login redirect. The result renders in
 * the POST response itself (no redirect), so the identifier never goes into a URL or a flashed session value.
 */
final class TrackOrderController extends Controller
{
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly TrackOrderService $tracking) {}

    public function show(Request $request): Response
    {
        // A signed-in customer's "Track Order" button leaves the id here once; it fills the input and is cleared.
        $prefill = $request->hasSession() ? $request->session()->pull('track_order.prefill') : null;

        return response()->view('storefront.track-order', ['prefill' => is_string($prefill) ? $prefill : null])
            ->header('Cache-Control', self::NO_STORE);
    }

    public function lookup(TrackOrderRequest $request): Response
    {
        return response()->view('storefront.track-order', ['result' => $this->tracking->lookup($request->validated('tracking_id'))])
            ->header('Cache-Control', self::NO_STORE);
    }

    /**
     * 4.14.5: the account page's Track Order button. The customer's OWN order is resolved on the server (the client
     * sends only the order number), the id goes to the session as a one-time value, and the public page pre-fills it
     * without submitting. Not a query string: the Meta Pixel sends full page URLs, and a tracking id must not travel there.
     */
    public function prefill(Request $request): RedirectResponse
    {
        $orderNumber = strtoupper(trim((string) $request->input('order_number')));
        $order = Order::query()->where('customer_id', $request->user('customer')->customer_id)->where('order_number', $orderNumber)->first(['id']);
        $shipment = $order === null ? null : Shipment::query()->where('order_id', $order->id)->first(['courier_order_id', 'shipment_status']);

        if ($shipment?->courier_order_id !== null && $shipment->shipment_status->ordinal() >= ShipmentStatus::CREATED->ordinal()
            && ! in_array($shipment->shipment_status, [ShipmentStatus::CREATION_FAILED], true)) {
            $request->session()->put('track_order.prefill', $shipment->courier_order_id);
        }

        return redirect()->route('storefront.track-order');
    }
}
