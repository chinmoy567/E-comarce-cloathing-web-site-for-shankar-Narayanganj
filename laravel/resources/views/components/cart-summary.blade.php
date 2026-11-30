{{-- The sticky cart summary. Renders only values from the CartResponse; nothing here is calculated in the browser. --}}
@props(['cart'])

@php($coupon = $cart['coupon'] ?? null)

<section aria-label="Order summary" class="sticky bottom-14 z-20 mt-lg border-t border-border bg-white p-lg shadow-sm md:static md:rounded md:border">
    <dl class="space-y-sm text-sm">
        <div class="flex items-baseline justify-between">
            <dt class="text-text-secondary">Subtotal ({{ $cart['itemCount'] }} {{ $cart['itemCount'] === 1 ? 'item' : 'items' }})</dt>
            <dd data-subtotal class="text-base font-bold text-text-primary">{{ format_bdt($cart['merchandiseSubtotal']) }}</dd>
        </div>
        @if ($coupon)
            <div class="flex items-baseline justify-between">
                <dt class="text-text-secondary">Discount ({{ $coupon['code'] }})</dt>
                <dd data-discount class="font-semibold text-accent">&minus; {{ format_bdt($coupon['discountAmount']) }}</dd>
            </div>
            <div class="flex items-baseline justify-between">
                <dt class="text-text-secondary">Subtotal after discount</dt>
                <dd data-discounted-subtotal class="text-base font-bold text-text-primary">{{ format_bdt($coupon['discountedSubtotal']) }}</dd>
            </div>
        @endif
        <div class="flex items-baseline justify-between">
            <dt class="text-text-secondary">Shipping</dt>
            <dd class="text-text-secondary">Calculated at checkout</dd>
        </div>
    </dl>

    <x-coupon-box :coupon="$coupon" :error="$cart['couponError'] ?? null" />

    @if ($cart['hasUnavailableLines'])
        <p role="alert" class="mt-md text-xs text-error">Some items cannot be ordered. Fix them above to continue.</p>
    @endif

    <div class="mt-lg flex flex-col gap-sm">
        {{-- Spec 18 attaches the InitiateCheckout event here. The server re-checks everything at checkout (spec 11). --}}
        @if (Route::has('checkout') && ! $cart['hasUnavailableLines'])
            <a href="{{ route('checkout') }}" data-checkout class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-bold text-white hover:bg-primary-hover">Checkout</a>
        @else
            <button type="button" data-checkout disabled aria-disabled="true" class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-bold text-white opacity-60">Checkout</button>
        @endif
        <a href="{{ route('storefront.products') }}" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Continue Shopping</a>
    </div>
</section>
