{{--
    The coupon form, used to create and to edit (10-coupon §8.3). $coupon is null when creating. Start and end are typed in
    Asia/Dhaka and stored in UTC by the server. There is no product/category control: v1 coupons apply to every product
    (§8.12), and a "Specific customer" choice is shown as coming soon rather than a setting that does nothing.
--}}
@php
    $tz = config('site.timezone', 'Asia/Dhaka');
    $local = fn ($date) => $date ? $date->setTimezone($tz)->format('Y-m-d\TH:i') : null;
    $type = old('discount_type', $coupon?->discount_type?->value ?? 'PERCENTAGE');
    $eligibility = old('customer_eligibility', $coupon?->customer_eligibility?->value ?? 'ALL_CUSTOMERS');
    $money = fn ($v) => $v === null ? null : rtrim(rtrim((string) $v, '0'), '.');
@endphp

<form method="POST" action="{{ $action }}" x-data="couponForm" data-type="{{ $type }}" x-on:submit="start" class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
    @csrf
    @if ($method !== 'POST') @method($method) @endif

    <x-field name="code" label="Coupon code" maxlength="64" :value="$coupon?->code" hint="Letters, numbers, dashes and underscores. Saved in capitals." />
    <x-field name="name" label="Name" maxlength="150" :value="$coupon?->name" hint="For your team. Customers do not see it." />

    <div class="md:col-span-2">
        <label for="description" class="block text-xs font-semibold text-text-primary">Description</label>
        <textarea id="description" name="description" rows="2" maxlength="2000" class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none">{{ old('description', $coupon?->description) }}</textarea>
        @error('description')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <fieldset class="md:col-span-2">
        <legend class="text-xs font-semibold text-text-primary">Discount type <span class="text-error" aria-hidden="true">*</span></legend>
        <div class="mt-xs flex flex-wrap gap-lg">
            <label class="inline-flex min-h-11 items-center gap-sm text-sm text-text-primary">
                <input type="radio" name="discount_type" value="PERCENTAGE" @checked($type === 'PERCENTAGE') x-on:change="choose" class="size-5"> Percentage off
            </label>
            <label class="inline-flex min-h-11 items-center gap-sm text-sm text-text-primary">
                <input type="radio" name="discount_type" value="FIXED_AMOUNT" @checked($type === 'FIXED_AMOUNT') x-on:change="choose" class="size-5"> Fixed amount off
            </label>
        </div>
        @error('discount_type')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </fieldset>

    <div>
        <label for="discount_value" class="block text-xs font-semibold text-text-primary"><span x-text="valueLabel">Discount</span> <span class="text-error" aria-hidden="true">*</span></label>
        <input id="discount_value" name="discount_value" type="text" inputmode="decimal" required maxlength="13" value="{{ old('discount_value', $money($coupon?->discount_value)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('discount_value') border-2 border-error @else border-border @enderror">
        @error('discount_value')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div x-show="isPercentage">
        <label for="maximum_discount_amount" class="block text-xs font-semibold text-text-primary">Maximum discount (৳)</label>
        <input id="maximum_discount_amount" name="maximum_discount_amount" type="text" inputmode="decimal" maxlength="13" x-ref="maximum" value="{{ old('maximum_discount_amount', $money($coupon?->maximum_discount_amount)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('maximum_discount_amount') border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary">Optional. Caps a percentage discount.</p>
        @error('maximum_discount_amount')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div>
        <label for="minimum_order_amount" class="block text-xs font-semibold text-text-primary">Minimum order (৳)</label>
        <input id="minimum_order_amount" name="minimum_order_amount" type="text" inputmode="decimal" maxlength="13" value="{{ old('minimum_order_amount', $money($coupon?->minimum_order_amount)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('minimum_order_amount') border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary">Optional. Checked against the product subtotal, not shipping.</p>
        @error('minimum_order_amount')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div>
        <label for="starts_at" class="block text-xs font-semibold text-text-primary">Starts <span class="text-error" aria-hidden="true">*</span> <span class="font-normal text-text-secondary">(Bangladesh time)</span></label>
        <input id="starts_at" name="starts_at" type="datetime-local" required value="{{ old('starts_at', $local($coupon?->starts_at)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('starts_at') border-2 border-error @else border-border @enderror">
        @error('starts_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>
    <div>
        <label for="expires_at" class="block text-xs font-semibold text-text-primary">Ends <span class="text-error" aria-hidden="true">*</span> <span class="font-normal text-text-secondary">(Bangladesh time)</span></label>
        <input id="expires_at" name="expires_at" type="datetime-local" required value="{{ old('expires_at', $local($coupon?->expires_at)) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('expires_at') border-2 border-error @else border-border @enderror">
        @error('expires_at')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div>
        <label for="usage_limit" class="block text-xs font-semibold text-text-primary">Total uses allowed</label>
        <input id="usage_limit" name="usage_limit" type="number" inputmode="numeric" min="1" value="{{ old('usage_limit', $coupon?->usage_limit) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('usage_limit') border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary">Leave empty for no limit.</p>
        @error('usage_limit')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>
    <div>
        <label for="per_customer_limit" class="block text-xs font-semibold text-text-primary">Uses per customer</label>
        <input id="per_customer_limit" name="per_customer_limit" type="number" inputmode="numeric" min="1" value="{{ old('per_customer_limit', $coupon?->per_customer_limit) }}"
               class="mt-xs block min-h-11 w-full rounded border px-md text-base focus:border-2 focus:border-primary focus:outline-none @error('per_customer_limit') border-2 border-error @else border-border @enderror">
        <p class="mt-xs text-xs text-text-secondary">Leave empty for no limit. Guests are counted by phone number.</p>
        @error('per_customer_limit')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div class="md:col-span-2">
        <label for="customer_eligibility" class="block text-xs font-semibold text-text-primary">Who can use it <span class="text-error" aria-hidden="true">*</span></label>
        <select id="customer_eligibility" name="customer_eligibility" required class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none md:max-w-sm">
            <option value="ALL_CUSTOMERS" @selected($eligibility === 'ALL_CUSTOMERS')>Everyone, including guests</option>
            <option value="REGISTERED_CUSTOMERS_ONLY" @selected($eligibility === 'REGISTERED_CUSTOMERS_ONLY')>Registered customers only</option>
            <option value="SPECIFIC_CUSTOMER" disabled>One specific customer (coming soon)</option>
        </select>
        @error('customer_eligibility')<p class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
    </div>

    <div class="md:col-span-2 md:w-48"><x-button>{{ $submit }}</x-button></div>
</form>
