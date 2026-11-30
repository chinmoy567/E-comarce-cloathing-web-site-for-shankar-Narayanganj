<?php

namespace App\Http\Controllers\Api;

use App\Enums\MetaEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\AnalyticsEventRequest;
use App\Jobs\SendMetaEvent;
use App\Services\Cart\CartPricingService;
use App\Services\Cart\CartService;
use App\Services\Coupons\CartCouponService;
use App\Services\Meta\MetaUserData;
use App\Services\Meta\ServerValue;
use App\Support\ApiResponse;
use App\Support\MetaEventContract;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/analytics/event: browser-initiated events reach the Conversions API with the same event_id the Pixel used
 * (08-analytics-meta 6.4). It answers 202 at once and queues the send, so a Meta outage cannot slow or fail a customer
 * action (6.8). Purchase is rejected by the request: it is server-initiated only (6.3).
 *
 * Money is never read from the client (10-coupon 8.31): for InitiateCheckout and AddPaymentInfo the server prices the
 * visitor's own cart (merchandise subtotal less the applied coupon); for the other events it prices the submitted ids from
 * the catalogue. A price failure only drops the value; it never fails the request.
 */
final class AnalyticsEventController extends Controller
{
    public function __construct(
        private readonly ServerValue $values,
        private readonly CartService $carts,
        private readonly CartPricingService $cartPricing,
        private readonly CartCouponService $coupons,
    ) {}

    public function __invoke(AnalyticsEventRequest $request): JsonResponse
    {
        $data = $request->validated();
        $name = (string) $data['eventName'];
        $body = (array) ($data['payload'] ?? []);

        $payload = [
            'event_name' => $name,
            'event_id' => (string) $data['eventId'],
            'event_time' => time(),
            'event_source_url' => (string) $data['eventSourceUrl'],
        ];
        if (isset($body['searchString'])) {
            $payload['search_string'] = (string) $body['searchString'];
        }
        if (! empty($body['contentIds'])) {
            $payload['content_ids'] = array_values(array_map('strval', $body['contentIds']));
        }

        try {
            $payload += $this->priced($request, $name, (array) ($body['contents'] ?? []));
        } catch (Throwable $e) {
            Log::error('meta value resolution failed', ['error' => $e::class]);
        }

        // Only network and browser data: no account is read at this public endpoint, so no email, phone or name is sent.
        // Meta's own cookies are first-party on this origin; the body fields are a fallback.
        $user = MetaUserData::from(
            ip: $request->ip(),
            userAgent: $request->userAgent(),
            fbp: $request->cookie('_fbp') ?? ($data['fbp'] ?? null),
            fbc: $request->cookie('_fbc') ?? ($data['fbc'] ?? null),
        );

        SendMetaEvent::dispatch($payload, $user->toArray());

        return ApiResponse::ok(['eventId' => $payload['event_id']], 202);
    }

    /**
     * @param  list<array{id: string, quantity: int}>  $contents
     * @return array<string, mixed>
     */
    private function priced(Request $request, string $name, array $contents): array
    {
        if ($name === MetaEvent::INITIATE_CHECKOUT->value || $name === MetaEvent::ADD_PAYMENT_INFO->value) {
            return $this->cartValue($request);
        }

        $resolved = $this->values->resolveContents($contents);
        if ($resolved === null) {
            return [];
        }

        return [
            'content_type' => 'product',
            'content_ids' => array_column($resolved['contents'], 'id'),
            'contents' => $resolved['contents'],
            'num_items' => array_sum(array_column($resolved['contents'], 'quantity')),
            'value' => $resolved['value'],
            'currency' => MetaEventContract::CURRENCY,
        ];
    }

    /** The visitor's own cart, priced by the server: what they would pay for the goods now, after any coupon. @return array<string, mixed> */
    private function cartValue(Request $request): array
    {
        $cart = $this->carts->resolve($request, create: false);
        $priced = $cart === null ? null : $this->cartPricing->resolveCartForPricing($cart->id);
        if ($priced === null || $priced->lines === []) {
            return [];
        }

        $minor = Money::toMinor($priced->merchandiseSubtotal);
        $coupon = $this->coupons->current($request)['result'];
        if ($coupon !== null && $coupon->valid) {
            $minor = max(0, $minor - Money::toMinor((string) $coupon->discountAmount));
        }

        $contents = array_map(fn (array $l) => ['id' => (string) $l['variant_id'], 'quantity' => (int) $l['quantity'], 'item_price' => (float) $l['unit_price']], $priced->lines);

        return [
            'content_type' => 'product',
            'content_ids' => array_column($contents, 'id'),
            'contents' => $contents,
            'num_items' => array_sum(array_column($contents, 'quantity')),
            'value' => (float) Money::fromMinor($minor),
            'currency' => MetaEventContract::CURRENCY,
        ];
    }
}
