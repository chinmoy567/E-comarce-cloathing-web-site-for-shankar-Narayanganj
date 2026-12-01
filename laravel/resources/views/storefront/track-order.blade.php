@extends('layouts.storefront')

@section('title', 'Track Order')

@push('seo')
    <x-seo title="Track Order" description="Track your parcel with the Order ID or Tracking ID from the courier." :canonical="site_url('track-order')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

{{-- Public: no session check, no login redirect (04-courier 4.14). The key is the courier's Order ID / Tracking ID, never
     the store Order Number (4.15). The result renders in the POST response itself, so the id never lands in a URL. --}}
@section('content')
    <section class="mx-auto w-full max-w-narrow px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Track Your Order</h1>
        <p class="mt-sm text-sm text-text-secondary">You can find your Order ID or Tracking ID in the SMS sent by the courier, or on your order confirmation once the shipment has been created.</p>

        <form method="POST" action="{{ route('storefront.track-order.lookup') }}" novalidate
              x-data="{{ isset($retryAfter) ? 'rateLimited' : 'submitOnce' }}" x-on:submit="start"
              @isset($retryAfter) data-retry-after="{{ (int) $retryAfter }}" @endisset
              class="mt-2xl space-y-lg rounded border border-border bg-white p-lg">
            @csrf
            @error('credentials')
                <p role="alert" class="rounded border border-error px-md py-sm text-sm text-error">{{ $message }}</p>
            @enderror
            <div>
                <label for="tracking_id" class="block text-xs font-semibold text-text-primary">Order ID / Tracking ID<span class="text-error" aria-hidden="true"> *</span></label>
                <input id="tracking_id" name="tracking_id" type="text" required minlength="4" maxlength="64" pattern="[A-Za-z0-9_\-]{4,64}"
                       value="{{ old('tracking_id', $prefill ?? '') }}" autocomplete="off" autocapitalize="off" spellcheck="false"
                       @error('tracking_id') aria-invalid="true" aria-describedby="tracking_id-error" @enderror
                       class="mt-xs block min-h-11 w-full rounded border px-md font-mono text-base focus:border-2 focus:border-primary focus:outline-none @error('tracking_id') border-2 border-error @else border-border @enderror">
                @error('tracking_id')<p id="tracking_id-error" role="alert" class="mt-xs text-sm text-error">{{ $message }}</p>@enderror
            </div>
            @isset($retryAfter)
                <p class="text-sm text-text-secondary" x-show="locked" aria-live="polite">You can try again in <span x-text="label"></span>.</p>
            @endisset
            <button type="submit" x-bind:disabled="{{ isset($retryAfter) ? 'blocked' : 'busy' }}"
                    class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active disabled:opacity-60">Track Order</button>
        </form>

        @isset($result)
            <div class="mt-2xl">
                @if ($result['found'])
                    <x-orders.tracking-result :result="$result" />
                @else
                    <x-orders.tracking-not-found :message="$result['message']" :reason="$result['reason']" />
                @endif
            </div>
        @endisset

        <p class="mt-2xl text-sm text-text-secondary">Want the full picture, including payment status? <a class="inline-flex min-h-11 items-center text-primary underline" href="{{ route('storefront.order-lookup') }}">Look up your order with your Order Number and phone number</a>.</p>
    </section>
@endsection
