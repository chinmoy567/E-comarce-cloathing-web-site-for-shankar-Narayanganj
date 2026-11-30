{{--
    Apply / remove a coupon (spec 10, 10-coupon §8.15a). $coupon is the server's answer for the code the visitor applied
    (or null). Alpine only sends the code and shows what the server says; the discount shown here is never worked out in
    the browser. Without JavaScript the forms post and redirect back with the same messages.
--}}
@props(['coupon' => null, 'error' => null])

<div x-data="couponBox" data-applied="{{ $coupon['code'] ?? '' }}" class="mt-md border-t border-border pt-md">
    @if ($coupon)
        <div data-coupon-applied class="flex items-start justify-between gap-md rounded border border-success bg-white px-md py-sm">
            <p class="text-sm text-text-primary"><span class="font-semibold">{{ $coupon['code'] }}</span> applied. {{ $coupon['message'] }}</p>
            <form method="POST" action="{{ route('cart.coupon.remove') }}" x-on:submit.prevent="remove">
                @csrf @method('DELETE')
                <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-11 items-center px-sm text-sm font-semibold text-text-secondary underline hover:text-primary">Remove</button>
            </form>
        </div>
    @endif

    <form method="POST" action="{{ route('cart.coupon.apply') }}" x-on:submit.prevent="apply" class="mt-sm" novalidate>
        @csrf
        <label for="coupon-code" class="block text-xs font-semibold text-text-primary">{{ $coupon ? 'Use a different coupon' : 'Discount / Coupon' }}</label>
        <div class="mt-xs flex gap-sm">
            <input id="coupon-code" name="code" type="text" maxlength="64" autocomplete="off" autocapitalize="characters" spellcheck="false" required
                   placeholder="Enter coupon code" x-ref="code"
                   class="block min-h-11 min-w-0 flex-1 rounded border border-border px-md text-base uppercase placeholder:normal-case focus:border-2 focus:border-primary focus:outline-none">
            <button type="submit" x-bind:disabled="busy" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded border border-primary px-lg font-semibold text-primary hover:bg-surface disabled:opacity-60">Apply</button>
        </div>
        <p x-show="message" x-cloak x-text="message" role="alert" class="mt-xs text-sm text-error"></p>
        @if ($error)
            <p role="alert" data-coupon-error class="mt-xs text-sm text-error">{{ $error }}</p>
        @endif
    </form>
</div>
