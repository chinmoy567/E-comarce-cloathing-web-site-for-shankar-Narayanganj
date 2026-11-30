@extends('layouts.storefront')

@section('title', 'Order confirmed')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    {{-- No account prompt here: the storefront never asks for one after checkout (02-customer 2.9.8). --}}
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <div class="text-center">
            <svg class="mx-auto size-14 text-success" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m8 12 3 3 5-6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <h1 class="mt-md text-2xl font-bold text-text-primary">Order Confirmed</h1>
            <p class="mt-sm text-sm text-text-secondary">Your order number</p>
            <p class="mt-xs font-mono text-base font-bold text-text-primary" data-order-number>{{ $order->order_number }}</p>
            <p class="mt-sm text-sm text-text-secondary">Keep this number and your phone number. You will need both to look up this order.</p>
        </div>

        @if ($bkash)
            <div class="mt-2xl rounded border border-border bg-white p-lg" x-data="paymentSubmit">
                <h2 class="text-lg font-semibold text-text-primary">bKash payment</h2>
                @if (request('payment') === 'failed' && ! $hasTransactionId && ! $hasProof)
                    <p role="alert" class="mt-sm text-sm text-error">We could not save your payment details yet. Please submit them below.</p>
                @endif
                @if ($canSubmitPayment)
                    <p class="mt-sm text-sm text-text-primary">Send <strong>{{ format_bdt($bkash['amountToSend']) }}</strong> to <span class="font-mono font-bold">{{ $bkash['merchantNumber'] }}</span> with bKash Send Money, then submit the Transaction ID.</p>
                    @if ($order->payment_status === \App\Enums\PaymentStatus::REJECTED)
                        <p role="alert" class="mt-sm text-sm text-error">We could not verify your last payment details. Please check them and submit the correct bKash Transaction ID below.</p>
                    @elseif ($hasTransactionId || $hasProof)
                        <p class="mt-sm text-sm text-text-secondary">We have received your payment details and will verify them. You can send them again below to correct them.</p>
                    @endif
                    <p x-show="done" x-cloak role="status" class="mt-md rounded border border-success bg-white px-lg py-md text-sm text-text-primary">Thank you. We have your payment details and will verify them.</p>
                    <form x-ref="form" x-on:submit.prevent="send" data-action="{{ route('api.orders.payment', $order->order_number) }}" enctype="multipart/form-data" novalidate class="mt-md space-y-md">
                        <input type="hidden" name="phone_number" value="{{ $order->phone_number }}">
                        <div>
                            <label for="transaction_id" class="block text-xs font-semibold text-text-primary">bKash Transaction ID</label>
                            <input id="transaction_id" name="transaction_id" type="text" maxlength="64" autocomplete="off" autocapitalize="characters" class="mt-xs block min-h-11 w-full rounded border border-border px-md font-mono text-base focus:border-2 focus:border-primary focus:outline-none">
                        </div>
                        <div>
                            <label for="screenshot" class="block text-xs font-semibold text-text-primary">Payment screenshot (optional)</label>
                            <input id="screenshot" name="screenshot" type="file" accept="image/jpeg,image/png,image/webp" class="mt-xs block w-full rounded border border-dashed border-border p-md text-sm">
                        </div>
                        <p x-show="hasError" x-cloak x-text="error" role="alert" class="text-sm text-error"></p>
                        <button type="submit" x-bind:disabled="busy" class="min-h-11 w-full rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover disabled:opacity-60">Submit payment details</button>
                    </form>
                @else
                    <p class="mt-sm text-sm text-text-secondary">Your payment is being handled. Nothing more is needed from you here.</p>
                @endif
            </div>
        @else
            <div class="mt-2xl rounded border border-[#059669] bg-[#D1FAE5] p-lg text-sm text-text-primary">
                <p class="font-semibold">Cash on Delivery</p>
                <p class="mt-xs">{{ $codMessage }} Please keep {{ format_bdt($order->total_amount) }} ready for delivery.</p>
            </div>
        @endif

        <div class="mt-lg rounded border border-border bg-white p-lg">
            <h2 class="text-lg font-semibold text-text-primary">Order summary</h2>
            <ul class="mt-md divide-y divide-border">
                @foreach ($order->items as $item)
                    <li class="flex justify-between gap-md py-sm text-sm">
                        <span class="min-w-0">
                            <span class="block font-semibold text-text-primary">{{ $item->product_name }}</span>
                            @if ($item->variant_description)<span class="block text-xs text-text-secondary">{{ $item->variant_description }}</span>@endif
                            <span class="block text-xs text-text-secondary">Qty {{ $item->quantity }}</span>
                        </span>
                        <span class="shrink-0 font-semibold">{{ format_bdt($item->line_total) }}</span>
                    </li>
                @endforeach
            </ul>
            <dl class="mt-md space-y-sm border-t border-border pt-md text-sm">
                <div class="flex justify-between"><dt class="text-text-secondary">Subtotal</dt><dd>{{ format_bdt($order->subtotal) }}</dd></div>
                @if ($order->coupon_code)
                    <div class="flex justify-between"><dt class="text-text-secondary">Discount ({{ $order->coupon_code }})</dt><dd class="text-accent">&minus; {{ format_bdt($order->discount_amount) }}</dd></div>
                @endif
                <div class="flex justify-between"><dt class="text-text-secondary">Delivery</dt><dd>{{ format_bdt($order->shipping_amount) }}</dd></div>
                <div class="flex justify-between border-t border-border pt-sm text-base"><dt class="font-bold">Total</dt><dd class="font-bold" data-total>{{ format_bdt($order->total_amount) }}</dd></div>
            </dl>
            <p class="mt-md text-sm text-text-secondary">Deliver to: {{ $order->full_name }}, {{ $order->detailed_address }}, {{ $order->ward_unit_name }}, {{ $order->area_unit_name }}, {{ $order->district }}</p>
        </div>

        <div class="mt-lg space-y-sm text-center text-sm text-text-secondary">
            {{-- 4.14.7: no promise of tracking before a parcel exists; the lookup works now, Track Order once it ships. --}}
            <p>You can track your shipment once it has been created by the courier. Until then, check your order any time with your Order Number and phone number.</p>
            <p>
                <a href="{{ route('storefront.order-lookup') }}" class="inline-flex min-h-11 items-center font-semibold text-primary underline">Look up your order</a>
                <span aria-hidden="true">&middot;</span>
                <a href="{{ route('storefront.track-order') }}" class="inline-flex min-h-11 items-center font-semibold text-primary underline">Track Order</a>
            </p>
            <a href="{{ route('storefront.products') }}" class="inline-flex min-h-11 items-center justify-center rounded border border-border bg-white px-2xl font-semibold text-text-primary hover:bg-surface">Continue Shopping</a>
        </div>
    </section>
@endsection
