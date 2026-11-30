{{-- A found Track Order result: shipment status only (4.14.6). No order status, order number, payment data, full
     address or internal id is ever in $result. --}}
@props(['result'])
<div {{ $attributes->class('rounded border border-border bg-white p-lg') }} role="region" aria-live="polite" aria-labelledby="track-heading">
    <h2 id="track-heading" tabindex="-1" autofocus class="text-lg font-semibold text-text-primary">Tracking ID <span class="break-all font-mono" data-tracking-id>{{ $result['trackingId'] }}</span></h2>
    <p class="mt-xs text-sm text-text-secondary">Courier: <span data-courier>{{ $result['courierName'] }}</span></p>
    <p class="mt-md text-sm"><span class="text-text-secondary">Shipment status:</span> <span class="rounded border border-border px-sm py-xs font-semibold text-text-primary" data-status="shipment">{{ status_label($result['shipmentStatus']) }}</span></p>
    <x-orders.progress-trail class="mt-xl" :events="$result['events']" :current-status="$result['shipmentStatus']" />
    @if ($result['estimatedDeliveryAt'])
        <p class="mt-lg text-sm"><span class="text-text-secondary">Estimated delivery:</span> {{ $result['estimatedDeliveryAt']->timezone('Asia/Dhaka')->format('d M Y') }}</p>
    @endif
    @if ($result['deliveryAreaSummary'])
        <p class="mt-sm text-sm text-text-secondary">Delivering to {{ $result['deliveryAreaSummary'] }}</p>
    @endif
    @if ($result['courierTrackingUrl'])
        <p class="mt-lg"><a href="{{ $result['courierTrackingUrl'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary underline">Open the courier's tracking page</a></p>
    @endif
</div>
