@extends('layouts.storefront')

@section('title', 'My wishlist')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-page px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">My wishlist</h1>

        @if ($products->isEmpty())
            <div class="mt-lg rounded border border-border bg-white p-2xl text-center">
                <p class="text-base font-semibold text-text-primary">Your wishlist is empty</p>
                <p class="mt-sm text-sm text-text-secondary">Save products you like and find them here later.</p>
                <a href="{{ route('storefront.products') }}" class="mt-lg inline-flex min-h-11 items-center justify-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover">Continue Shopping</a>
            </div>
        @else
            <div class="mt-lg"><x-product-grid :products="$products" /></div>
        @endif
    </section>
@endsection
