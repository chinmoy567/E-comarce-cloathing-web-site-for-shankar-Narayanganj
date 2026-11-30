{{--
    The delivery charge on the cart (spec 21, build step 13). It reads "Calculated at checkout" until the visitor picks a
    district and area type; then the server prices it (POST /api/checkout/validate, which also applies the cart's coupon
    and the free-shipping rule). Alpine only sends the choice and shows the answer: no amount is worked out in the browser
    and nothing is guessed before a district is known. The choice is kept in sessionStorage so it survives the cart
    re-rendering after a quantity or coupon change. It is advisory: the order recomputes the charge on the server.
--}}
@props(['districts', 'registered' => false])

<div x-data="shippingEstimate" data-registered="{{ $registered ? 1 : 0 }}" class="mt-sm space-y-sm border-t border-border pt-sm text-sm" data-testid="shipping-estimate">
    <div class="flex items-baseline justify-between" aria-live="polite" x-bind:aria-busy="busy">
        <span class="text-text-secondary">Shipping</span>
        <span data-shipping-line x-text="line" class="text-text-secondary">Calculated at checkout</span>
    </div>
    <p x-show="zone" x-cloak data-shipping-zone x-text="zone" class="text-xs text-text-secondary"></p>
    <p x-show="hint" x-cloak role="status" data-shipping-hint x-text="hint" class="text-xs text-text-primary"></p>
    <p x-show="error" x-cloak role="alert" x-text="error" class="text-xs text-error"></p>

    @if ($registered)
        <p class="text-xs text-text-secondary">Based on the delivery address saved in your account.</p>
    @else
    <div class="grid grid-cols-2 gap-sm">
        <div>
            <label for="ship-district" class="block text-xs font-semibold text-text-primary">District</label>
            <select id="ship-district" x-model="district" x-on:change="changed" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">Choose</option>
                @foreach ($districts as $name)
                    <option value="{{ $name }}">{{ $name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="ship-area" class="block text-xs font-semibold text-text-primary">Area type</label>
            <select id="ship-area" x-model="areaType" x-on:change="changed" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">Choose</option>
                <option value="THANA">Thana (city)</option>
                <option value="UPAZILA">Upazila</option>
            </select>
        </div>
    </div>
    @endif
</div>
