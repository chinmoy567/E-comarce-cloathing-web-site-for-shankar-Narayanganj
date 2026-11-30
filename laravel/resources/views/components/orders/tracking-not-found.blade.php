{{-- The server message, verbatim. The guest-lookup link is offered ONLY for the NOT_AVAILABLE_YET reason (4.14.4). --}}
@props(['message', 'reason' => 'GENERIC'])
<div {{ $attributes->class('rounded border border-border bg-white p-lg') }}>
    <p role="status" aria-live="polite" class="text-sm text-text-primary" data-not-found data-reason="{{ $reason }}">{{ $message }}</p>
    @if ($reason === 'NOT_AVAILABLE_YET')
        <p class="mt-md"><a data-lookup-link href="{{ route('storefront.order-lookup') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary underline">Look up your order with your Order Number and phone number</a></p>
    @endif
</div>
