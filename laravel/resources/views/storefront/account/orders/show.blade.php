@extends('layouts.storefront')

@section('title', 'Order '.$order['orderNumber'])

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <x-meta-purchase-pixel :purchase="$order['purchasePixel']" />
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        @include('storefront.account._nav')
        <p class="text-sm"><a href="{{ route('account.orders') }}" class="inline-flex min-h-11 items-center text-primary underline">&larr; My orders</a></p>
        <h1 class="mt-sm text-2xl font-bold text-text-primary">Order <span class="break-all font-mono" data-order-number>{{ $order['orderNumber'] }}</span></h1>
        <p class="mt-xs text-xs text-text-secondary">Placed {{ $order['placedAt']->timezone('Asia/Dhaka')->format('d M Y, h:i A') }} &middot; {{ $order['paymentMethod']->value === 'BKASH' ? 'bKash' : 'Cash on Delivery' }}</p>
        <x-orders.status-badges class="mt-md" :order-status="$order['orderStatus']" :payment-status="$order['paymentStatus']" :shipment-status="$order['shipmentStatus']" />

        <div class="mt-lg rounded border border-border bg-white p-lg">
            <h2 class="text-base font-semibold text-text-primary">Delivery</h2>
            @if ($order['shipment'])
                <p class="mt-sm text-sm"><span class="text-text-secondary">Courier:</span> {{ $order['shipment']['courierName'] }}</p>
                <p class="mt-xs text-sm"><span class="text-text-secondary">Tracking ID:</span> <span class="break-all font-mono">{{ $order['shipment']['trackingId'] }}</span></p>
            @endif
            <x-account.track-order-action class="mt-md" :track-order="$order['trackOrder']" :order-number="$order['orderNumber']" />
            <p class="mt-md text-sm text-text-secondary">{{ $order['deliveryAddress'] }}</p>
        </div>

        <div class="mt-lg rounded border border-border bg-white p-lg">
            <h2 class="text-base font-semibold text-text-primary">Items</h2>
            <x-orders.items-and-amounts class="mt-md" :items="$order['items']" :amounts="$order['amounts']" :applied-coupon-code="$order['appliedCouponCode']" />
        </div>

        <div class="mt-lg rounded border border-border bg-white p-lg">
            <h2 class="text-base font-semibold text-text-primary">Progress</h2>
            @if ($order['statusHistory'] === [])
                <p class="mt-sm text-sm text-text-secondary">No updates yet.</p>
            @else
                <ol class="mt-md space-y-md" data-status-history>
                    @foreach ($order['statusHistory'] as $event)
                        <li class="flex items-start gap-md text-sm" data-kind="{{ $event['kind'] }}">
                            <span class="mt-xs inline-flex size-5 shrink-0 items-center justify-center rounded-full border-2 border-accent bg-accent text-xs text-white" aria-hidden="true">&#10003;</span>
                            <span>
                                <span class="block font-semibold text-text-primary">{{ ucfirst(strtolower($event['kind'])) }}: {{ status_label($event['status']) }}</span>
                                <time datetime="{{ $event['occurredAt']->toIso8601String() }}" class="block text-xs text-text-secondary">{{ $event['occurredAt']->timezone('Asia/Dhaka')->format('d M Y, h:i A') }}</time>
                            </span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>
@endsection
