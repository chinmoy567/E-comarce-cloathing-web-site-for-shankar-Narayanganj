{{-- The 2.9.6 guest lookup result. $order is the CustomerOrderService projection: no admin note, risk result, proof,
     full Transaction ID or internal id exists in it. --}}
@props(['order', 'phone' => null])
<x-meta-purchase-pixel :purchase="$order['purchasePixel']" />
<div {{ $attributes->class('rounded border border-border bg-white p-lg') }} role="region" aria-live="polite" aria-labelledby="order-heading">
    <h2 id="order-heading" tabindex="-1" autofocus class="text-lg font-semibold text-text-primary">Order <span class="break-all font-mono" data-order-number>{{ $order['orderNumber'] }}</span></h2>
    <p class="mt-xs text-xs text-text-secondary">Placed {{ $order['placedAt']->timezone('Asia/Dhaka')->format('d M Y, h:i A') }} &middot; {{ $order['paymentMethod']->value === 'BKASH' ? 'bKash' : 'Cash on Delivery' }}</p>
    <x-orders.status-badges class="mt-md" :order-status="$order['orderStatus']" :payment-status="$order['paymentStatus']" :shipment-status="$order['shipmentStatus']" />

    @if ($order['shipment'])
        <div class="mt-lg rounded border border-border bg-surface p-md text-sm" data-shipment>
            <p><span class="text-text-secondary">Courier:</span> {{ $order['shipment']['courierName'] }}</p>
            <p class="mt-xs"><span class="text-text-secondary">Tracking ID:</span> <span class="break-all font-mono">{{ $order['shipment']['trackingId'] }}</span></p>
            @if ($order['shipment']['trackingUrl'])
                <p class="mt-xs"><a href="{{ $order['shipment']['trackingUrl'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center font-semibold text-primary underline">Open the courier's tracking page</a></p>
            @endif
        </div>
    @else
        <p class="mt-lg text-sm text-text-secondary" data-shipment-none>Shipment: Not yet created</p>
    @endif

    <x-orders.items-and-amounts class="mt-lg" :items="$order['items']" :amounts="$order['amounts']" :applied-coupon-code="$order['appliedCouponCode']" />
    <p class="mt-md text-sm text-text-secondary">Delivering to {{ $order['deliveryAddressSummary'] }}</p>

    @if ($order['paymentResubmissionAllowed'] && $phone)
        {{-- Spec 11's resubmission, proved by order number + phone in the POST body (never a URL or browser storage). --}}
        <div class="mt-lg rounded border border-border p-md" x-data="paymentSubmit" data-resubmit>
            <h3 class="text-base font-semibold text-text-primary">Submit payment information</h3>
            <p x-show="done" x-cloak role="status" class="mt-sm text-sm text-text-primary">Thank you. We have your payment details and will verify them.</p>
            <form x-ref="form" x-on:submit.prevent="send" data-action="{{ route('api.orders.payment', $order['orderNumber']) }}" enctype="multipart/form-data" novalidate class="mt-md space-y-md">
                <input type="hidden" name="phone_number" value="{{ $phone }}">
                <div>
                    <label for="resubmit_transaction_id" class="block text-xs font-semibold text-text-primary">bKash Transaction ID</label>
                    <input id="resubmit_transaction_id" name="transaction_id" type="text" maxlength="64" autocomplete="off" autocapitalize="characters" class="mt-xs block min-h-11 w-full rounded border border-border px-md font-mono text-base focus:border-2 focus:border-primary focus:outline-none">
                </div>
                <p x-show="hasError" x-cloak x-text="error" role="alert" class="text-sm text-error"></p>
                <button type="submit" x-bind:disabled="busy" class="min-h-12 w-full rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover disabled:opacity-60 md:w-auto">Submit payment information</button>
            </form>
        </div>
    @endif
</div>
