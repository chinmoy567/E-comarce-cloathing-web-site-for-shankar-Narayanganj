{{-- 4.14.5: a Track Order button once a parcel exists; otherwise the honest wording and no button. The button posts the
     order number; the server looks up the customer's OWN tracking id and pre-fills the public page (never in a URL). --}}
@props(['trackOrder', 'orderNumber'])
@if ($trackOrder['available'])
    <form method="POST" action="{{ route('storefront.track-order.prefill') }}" {{ $attributes }}>
        @csrf
        <input type="hidden" name="order_number" value="{{ $orderNumber }}">
        <button type="submit" class="inline-flex min-h-12 items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Track Order</button>
    </form>
@else
    <div {{ $attributes->class('text-sm text-text-secondary') }} data-track-unavailable>
        <p>Shipment: Not yet created</p>
        <p>Tracking: Not available yet</p>
    </div>
@endif
