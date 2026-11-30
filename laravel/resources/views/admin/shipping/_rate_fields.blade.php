{{--
    The rate fields (spec 21). $prefix is '' for the rate form and 'rate.' when the rate is entered together with a new
    zone. The charge and the threshold show only for the strategies that use them: the threshold exists if and only if the
    strategy is "Free over threshold", the same all-or-nothing rule the database enforces. Alpine only shows and hides.
--}}
@php
    $name = fn (string $field) => $prefix === '' ? $field : 'rate['.$field.']';
    $key = fn (string $field) => $prefix.$field;
    $money = fn ($v) => $v === null ? null : (string) $v;
    $strategy = old($key('strategy'), $current?->strategy?->value ?? 'FLAT');
@endphp

<div x-data="rateFields" data-strategy="{{ $strategy }}" class="grid gap-md md:grid-cols-3">
    <div>
        <label for="{{ $name('strategy') }}" class="block text-xs font-semibold text-text-primary">Charge type <span class="text-error" aria-hidden="true">*</span></label>
        <select id="{{ $name('strategy') }}" name="{{ $name('strategy') }}" required x-on:change="choose" x-ref="strategy"
                class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            <option value="FLAT" @selected($strategy === 'FLAT')>Flat charge</option>
            <option value="FREE" @selected($strategy === 'FREE')>Free delivery</option>
            <option value="FREE_OVER_THRESHOLD" @selected($strategy === 'FREE_OVER_THRESHOLD')>Free over a minimum order</option>
        </select>
        @error($key('strategy'))<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div x-show="showCharge">
        <label for="{{ $name('flat_amount') }}" class="block text-xs font-semibold text-text-primary">Delivery charge (৳) <span class="text-error" aria-hidden="true">*</span></label>
        <input id="{{ $name('flat_amount') }}" name="{{ $name('flat_amount') }}" type="text" inputmode="decimal" maxlength="10" x-ref="charge"
               value="{{ old($key('flat_amount'), $money($current?->flat_amount)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error($key('flat_amount')) border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary" x-show="isThreshold">Charged when the order is below the minimum.</p>
        @error($key('flat_amount'))<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div x-show="isThreshold">
        <label for="{{ $name('free_over_amount') }}" class="block text-xs font-semibold text-text-primary">Free delivery from (৳) <span class="text-error" aria-hidden="true">*</span></label>
        <input id="{{ $name('free_over_amount') }}" name="{{ $name('free_over_amount') }}" type="text" inputmode="decimal" maxlength="10" x-ref="threshold"
               value="{{ old($key('free_over_amount'), $money($current?->free_over_amount)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error($key('free_over_amount')) border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary">Counted on the product subtotal after any coupon discount.</p>
        @error($key('free_over_amount'))<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>
</div>
