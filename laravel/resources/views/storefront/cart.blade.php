@extends('layouts.storefront')

@section('title', 'Shopping Cart')

@push('seo')
    <x-seo title="Shopping Cart" description="Review your shopping cart" :canonical="site_url('cart')" />
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    {{--
        Every number on this page was computed by the server (CartPricingService). Alpine.js only sends a change
        and then swaps in the freshly rendered #cart-region; it never adds up a price (frontend skill §2).
    --}}
    <div class="mx-auto max-w-page px-lg py-lg" x-data="cartPage" x-on:coupon-changed.window="refresh">
        <h1 class="text-xl font-bold text-text-primary">Cart</h1>

        <p x-show="error" x-cloak x-text="error" role="alert" class="mt-md rounded border border-error bg-white px-lg py-md text-sm text-error"></p>

        <div id="cart-region" x-ref="region" data-item-count="{{ $cart['itemCount'] }}" data-version="{{ $cart['version'] }}" x-bind:aria-busy="busy">
            @include('storefront._cart-region', ['cart' => $cart])
        </div>
    </div>
@endsection
