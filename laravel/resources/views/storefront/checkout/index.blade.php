@extends('layouts.storefront')

@section('title', 'Checkout')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    {{--
        Every amount here is the server's: the lines come from CartPricingService and the totals from
        /api/checkout/validate (CheckoutPricing). Alpine.js only moves between steps and sends what was typed
        (frontend skill 2). The server re-checks every field, price and coupon when the order is placed.
        Spec 18 attaches InitiateCheckout when the page opens and AddPaymentInfo when the payment step is shown.
    --}}
    @php
        $selectClass = 'mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none';
        $card = 'rounded border border-border bg-white p-lg';
    @endphp

    <div class="mx-auto max-w-page px-lg py-lg pb-28"
         x-data="checkoutPage"
         data-member="{{ $customer ? '1' : '0' }}"
         data-phone="{{ $customer?->phone_number }}"
         data-subtotal="{{ $cart['merchandiseSubtotal'] }}"
         data-lines="{{ json_encode(collect($cart['lines'])->map(fn ($l) => ['id' => $l['variantId'], 'quantity' => (int) $l['quantity']])->values()->all()) }}"
         data-coupon="{{ $couponCode }}"
         data-division="{{ old('division', $customer?->division) }}"
         data-district="{{ old('district', $customer?->district) }}"
         data-bkash="{{ $bkashNumber }}"
         data-method="{{ $codEnabled && $bkashNumber === '' ? 'COD' : '' }}">
        <div class="flex items-baseline justify-between">
            <h1 class="text-xl font-bold text-text-primary">Checkout</h1>
            <p class="text-sm font-semibold text-text-secondary" x-text="stepLabel" aria-live="polite">Step 1/3</p>
        </div>

        <p x-show="hasError" x-cloak x-text="error" role="alert" class="mt-md rounded border border-error bg-white px-lg py-md text-sm text-error"></p>

        <div class="mt-lg grid gap-lg md:grid-cols-3">
            <form x-ref="form" x-on:submit.prevent="place" novalidate enctype="multipart/form-data" class="space-y-lg md:col-span-2">
                {{-- Step 1: delivery --}}
                <section x-show="onStep1" class="{{ $card }}" aria-labelledby="step-delivery">
                    <h2 id="step-delivery" class="text-lg font-semibold text-text-primary">Delivery details</h2>

                    @if ($customer)
                        <div class="mt-md text-sm text-text-primary">
                            <p class="font-semibold">{{ $customer->full_name }}</p>
                            <p>{{ $customer->phone_number }}</p>
                            <p class="mt-xs text-text-secondary">
                                {{ $customer->detailed_address }}, {{ $customer->ward_unit_name }}, {{ $customer->area_unit_name }}, {{ $customer->district }}, {{ $customer->division }}@if ($customer->postal_code) - {{ $customer->postal_code }}@endif
                            </p>
                            <a href="{{ route('account.profile') }}" class="mt-sm inline-block font-semibold text-primary hover:underline">Edit in your profile</a>
                        </div>
                    @else
                        <div class="mt-md space-y-lg">
                            <x-field name="full_name" label="Full name" autocomplete="name" />
                            <x-field name="phone_number" label="Mobile number" type="tel" autocomplete="tel" inputmode="tel" hint="For example 01712345678" maxlength="20" />
                            <x-field name="email" label="Email (optional)" type="email" autocomplete="email" :required="false" />

                            <div>
                                <label for="division" class="block text-xs font-semibold text-text-primary">Division <span class="text-error" aria-hidden="true">*</span></label>
                                <select id="division" name="division" required x-model="division" class="{{ $selectClass }}">
                                    <option value="">Choose a division</option>
                                    @foreach ($geography as $g)
                                        <option value="{{ $g['name'] }}">{{ $g['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <label for="district" class="block text-xs font-semibold text-text-primary">District <span class="text-error" aria-hidden="true">*</span></label>
                                <select id="district" name="district" required x-model="district" x-on:change="districtChanged" class="{{ $selectClass }}">
                                    <option value="">Choose a district</option>
                                    @foreach ($geography as $g)
                                        @foreach ($g['districts'] as $d)
                                            <option value="{{ $d }}" data-division="{{ $g['name'] }}">{{ $d }}</option>
                                        @endforeach
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <label for="area_unit_type" class="block text-xs font-semibold text-text-primary">Area type <span class="text-error" aria-hidden="true">*</span></label>
                                <select id="area_unit_type" name="area_unit_type" required x-on:change="refresh" class="{{ $selectClass }}">
                                    @foreach ($areaTypes as $t)
                                        <option value="{{ $t->value }}">{{ $t === \App\Enums\AreaUnitType::THANA ? 'Thana (city)' : 'Upazila (rural)' }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-field name="area_unit_name" label="Upazila / Thana" />

                            <div>
                                <label for="ward_unit_type" class="block text-xs font-semibold text-text-primary">Ward type <span class="text-error" aria-hidden="true">*</span></label>
                                <select id="ward_unit_type" name="ward_unit_type" required class="{{ $selectClass }}">
                                    @foreach ($wardTypes as $t)
                                        <option value="{{ $t->value }}">{{ $t === \App\Enums\WardUnitType::WARD ? 'Ward (city)' : 'Union (rural)' }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <x-field name="ward_unit_name" label="Union / Ward" />

                            <div>
                                <label for="detailed_address" class="block text-xs font-semibold text-text-primary">Detailed address <span class="text-error" aria-hidden="true">*</span></label>
                                <textarea id="detailed_address" name="detailed_address" rows="3" maxlength="500" required class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none"></textarea>
                            </div>
                            <x-field name="postal_code" label="Postal code (optional)" inputmode="numeric" maxlength="20" :required="false" />
                        </div>
                    @endif

                    <div class="mt-lg">
                        <label for="delivery_instructions" class="block text-xs font-semibold text-text-primary">Delivery instructions (optional)</label>
                        <textarea id="delivery_instructions" name="delivery_instructions" rows="2" maxlength="250" class="mt-xs block w-full rounded border border-border px-md py-sm text-base focus:border-2 focus:border-primary focus:outline-none"></textarea>
                    </div>
                </section>

                {{-- Step 2: payment method and coupon --}}
                <section x-show="onStep2" x-cloak class="space-y-lg" aria-labelledby="step-payment">
                    <div class="{{ $card }}">
                        <h2 id="step-payment" class="text-lg font-semibold text-text-primary">Payment method</h2>
                        <div class="mt-md space-y-md" role="radiogroup" aria-labelledby="step-payment">
                            @if ($bkashNumber !== '')
                                <label class="flex min-h-14 cursor-pointer items-start gap-md rounded border border-border p-md has-[:checked]:border-2 has-[:checked]:border-primary">
                                    <input type="radio" name="payment_method" value="BKASH" x-bind:checked="isBkash" x-on:change="chooseBkash" class="mt-xs size-5">
                                    <span><span class="block font-semibold text-text-primary">bKash Send Money</span><span class="block text-sm text-text-secondary">Send money to our bKash account</span></span>
                                </label>
                            @endif
                            @if ($codEnabled)
                                <label class="flex min-h-14 cursor-pointer items-start gap-md rounded border border-border p-md has-[:checked]:border-2 has-[:checked]:border-primary">
                                    <input type="radio" name="payment_method" value="COD" x-bind:checked="isCod" x-on:change="chooseCod" class="mt-xs size-5">
                                    <span><span class="block font-semibold text-text-primary">Cash on Delivery</span><span class="block text-sm text-text-secondary">Pay when you receive the item</span></span>
                                </label>
                            @endif
                        </div>
                    </div>

                    <div class="{{ $card }}">
                        <label for="coupon_code" class="block text-sm font-semibold text-text-primary">Coupon code (optional)</label>
                        <div class="mt-xs flex gap-sm">
                            <input id="coupon_code" type="text" maxlength="64" autocomplete="off" x-model="couponCode" x-on:keydown.enter.prevent="refresh"
                                   class="block min-h-11 w-full rounded border border-border px-md text-base uppercase focus:border-2 focus:border-primary focus:outline-none">
                            <button type="button" x-on:click="refresh" class="min-h-11 shrink-0 rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Apply</button>
                        </div>
                        <p x-show="hasCouponNote" x-cloak x-text="couponNote" class="mt-xs text-sm text-text-secondary" role="status"></p>
                    </div>
                </section>

                {{-- Step 3: pay or confirm --}}
                <section x-show="onStep3" x-cloak class="{{ $card }}" aria-labelledby="step-confirm">
                    <h2 id="step-confirm" class="text-lg font-semibold text-text-primary">Review and place your order</h2>

                    <div x-show="isBkash" x-cloak class="mt-md space-y-md">
                        <div class="rounded bg-[#F9FAFB] p-md text-sm text-text-primary">
                            <ol class="list-decimal space-y-xs pl-xl">
                                <li>Open your bKash app and choose Send Money.</li>
                                <li>Send the exact amount shown below to this number.</li>
                                <li>Enter the Transaction ID from your bKash message. A screenshot helps us verify faster.</li>
                            </ol>
                            <div class="mt-md flex items-center justify-between gap-md rounded bg-[#DC143C] px-md py-sm text-white">
                                <span class="font-mono text-lg font-bold">{{ $bkashNumber }}</span>
                                <button type="button" x-on:click="copyNumber" class="rounded border border-white px-md py-xs text-sm font-semibold">Copy</button>
                            </div>
                            <p class="mt-md">Amount to send: <strong x-text="totalText"></strong></p>
                        </div>
                        <div>
                            <label for="transaction_id" class="block text-xs font-semibold text-text-primary">bKash Transaction ID</label>
                            <input id="transaction_id" name="transaction_id" type="text" maxlength="64" autocomplete="off" autocapitalize="characters"
                                   class="mt-xs block min-h-11 w-full rounded border border-border px-md font-mono text-base focus:border-2 focus:border-primary focus:outline-none">
                            <p class="mt-xs text-xs text-text-secondary">You can also add this after placing the order.</p>
                        </div>
                        <div>
                            <label for="screenshot" class="block text-xs font-semibold text-text-primary">Payment screenshot (optional)</label>
                            <input id="screenshot" name="screenshot" type="file" accept="image/jpeg,image/png,image/webp"
                                   class="mt-xs block w-full rounded border border-dashed border-border p-md text-sm">
                            <p class="mt-xs text-xs text-text-secondary">JPG, PNG or WebP, up to 5 MB. Tap to upload or take a photo.</p>
                        </div>
                    </div>

                    <div x-show="isCod" x-cloak class="mt-md space-y-md">
                        <div class="rounded border border-[#059669] bg-[#D1FAE5] p-md text-sm text-text-primary">
                            <p class="font-semibold">Cash on Delivery</p>
                            <p class="mt-xs">Our customer-care representative will call to confirm your order. Pay <strong x-text="totalText"></strong> when it arrives.</p>
                        </div>
                        <label class="flex items-start gap-md text-sm text-text-primary">
                            <input type="checkbox" x-model="terms" class="mt-xs size-5">
                            <span>I agree to be contacted to confirm this order and to pay the amount above on delivery.</span>
                        </label>
                    </div>

                    <p x-show="hasError" x-cloak x-text="error" role="alert" class="mt-md text-sm text-error"></p>
                </section>

                {{-- Sticky actions. On a phone the bar sits above the 56px bottom tabs (bottom-14); at bottom-0 the tabs covered Back / Continue. --}}
                <div class="fixed inset-x-0 bottom-14 z-30 border-t border-border bg-white p-md md:static md:border-0 md:bg-transparent md:p-0">
                    <div class="mx-auto flex max-w-page gap-sm">
                        <button type="button" x-show="notStep1" x-cloak x-on:click="back" class="min-h-12 shrink-0 rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">Back</button>
                        <button type="button" x-show="notLast" x-on:click="next" class="min-h-12 w-full rounded bg-primary px-lg font-bold text-white hover:bg-primary-hover">Continue</button>
                        <button type="submit" x-show="onStep3" x-cloak x-bind:disabled="cannotPlace" class="min-h-12 w-full rounded bg-primary px-lg font-bold text-white hover:bg-primary-hover disabled:opacity-60">
                            <span x-show="busy" x-cloak>Placing your order...</span><span x-show="!busy">Place Order</span>
                        </button>
                    </div>
                </div>
            </form>

            {{-- Summary: the server's lines and the server's totals --}}
            <aside class="{{ $card }} h-fit md:sticky md:top-lg" aria-label="Order summary">
                <h2 class="text-lg font-semibold text-text-primary">Order summary</h2>
                <ul class="mt-md divide-y divide-border">
                    @foreach ($cart['lines'] as $line)
                        <li class="flex justify-between gap-md py-sm text-sm">
                            <span class="min-w-0">
                                <span class="block truncate font-semibold text-text-primary">{{ $line['productName'] }}</span>
                                @if ($line['variantLabel'] !== '')<span class="block text-xs text-text-secondary">{{ $line['variantLabel'] }}</span>@endif
                                <span class="block text-xs text-text-secondary">Qty {{ $line['quantity'] }}</span>
                            </span>
                            <span class="shrink-0 font-semibold text-text-primary">{{ format_bdt($line['lineTotal']) }}</span>
                        </li>
                    @endforeach
                </ul>
                <dl class="mt-md space-y-sm border-t border-border pt-md text-sm">
                    <div class="flex justify-between"><dt class="text-text-secondary">Subtotal</dt><dd class="font-semibold" x-text="subtotalText">{{ format_bdt($cart['merchandiseSubtotal']) }}</dd></div>
                    <div x-show="hasDiscount" x-cloak class="flex justify-between"><dt class="text-text-secondary" x-text="discountLabel"></dt><dd class="font-semibold text-accent" x-text="discountText"></dd></div>
                    <div class="flex justify-between"><dt class="text-text-secondary">Delivery</dt><dd class="font-semibold" x-text="shippingText"></dd></div>
                    <div x-show="hasTotal" x-cloak class="flex justify-between border-t border-border pt-sm text-base"><dt class="font-bold">Total</dt><dd class="font-bold" x-text="totalText"></dd></div>
                </dl>
                <p x-show="hasShippingNote" x-cloak x-text="shippingNote" class="mt-sm text-xs text-text-secondary"></p>
            </aside>
        </div>
    </div>
@endsection
