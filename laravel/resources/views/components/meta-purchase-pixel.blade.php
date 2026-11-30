{{--
    The opportunistic Pixel copy of Purchase (spec 18, 08-analytics-meta 6.3, 6.4). Rendered on the customer order page and
    the guest lookup result. $purchase is the server's own data and is null until the order has reached CONFIRMED. The
    browser fires it once per id, with the same deterministic event_id the Conversions API copy used, so Meta deduplicates
    the two. It never posts to /api/analytics/event, which refuses Purchase.
--}}
@props(['purchase' => null])
@if ($purchase)
    <div hidden aria-hidden="true" data-purchase-pixel="{{ $purchase['eventId'] }}" data-purchase-params="{{ json_encode($purchase['params'], JSON_UNESCAPED_UNICODE) }}"></div>
@endif
