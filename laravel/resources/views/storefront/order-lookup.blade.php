@extends('layouts.storefront')

@section('title', 'Find Your Order')

@push('seo')
    <x-seo title="Find Your Order" description="Look up your order using your Order Number and phone number" :canonical="site_url('orders/lookup')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

{{-- Public guest lookup (02-customer 2.9.5 to 2.9.7): Order Number AND phone, together. Every failure, including bad
     input, shows the one generic message, so the page never says which field was wrong or whether an order exists. --}}
@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Look up your order</h1>
        <p class="mt-sm text-sm text-text-secondary">Enter the Order Number from your confirmation and the phone number you ordered with. This is different from <a class="text-primary underline" href="{{ route('storefront.track-order') }}">Track Order</a>, which uses the courier's tracking ID.</p>

        <form method="POST" action="{{ route('storefront.order-lookup.lookup') }}" novalidate
              x-data="{{ isset($retryAfter) ? 'rateLimited' : 'submitOnce' }}" x-on:submit="start"
              @isset($retryAfter) data-retry-after="{{ (int) $retryAfter }}" @endisset
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            @error('credentials')
                <p role="alert" class="rounded border border-error px-md py-sm text-sm text-error">{{ $message }}</p>
            @enderror
            <div>
                <label for="order_number" class="block text-xs font-semibold text-text-primary">Order Number<span class="text-error" aria-hidden="true"> *</span></label>
                <input id="order_number" name="order_number" type="text" required maxlength="40" value="{{ $orderNumber ?? '' }}" autocomplete="off" autocapitalize="characters" spellcheck="false"
                       class="mt-xs block min-h-11 w-full rounded border border-border px-md font-mono text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
            <div>
                <label for="phone_number" class="block text-xs font-semibold text-text-primary">Phone Number<span class="text-error" aria-hidden="true"> *</span></label>
                <input id="phone_number" name="phone_number" type="tel" inputmode="tel" required maxlength="32" placeholder="01XXXXXXXXX" autocomplete="tel"
                       class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
            </div>
            @isset($retryAfter)
                <p class="text-sm text-text-secondary" x-show="locked" aria-live="polite">You can try again in <span x-text="label"></span>.</p>
            @endisset
            <button type="submit" x-bind:disabled="{{ isset($retryAfter) ? 'blocked' : 'busy' }}"
                    class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">Find my order</button>
        </form>

        @if (isset($searched) && $searched)
            <div class="mt-2xl">
                @if ($order)
                    <x-orders.guest-result :order="$order" :phone="$phone" />
                @else
                    <p role="status" aria-live="polite" class="rounded border border-border bg-white p-lg text-sm text-text-primary" data-not-found>{{ \App\Services\Orders\CustomerOrderService::NOT_FOUND }}</p>
                @endif
            </div>
        @endif
    </section>
@endsection
