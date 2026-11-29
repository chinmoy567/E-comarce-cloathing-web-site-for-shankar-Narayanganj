@extends('layouts.storefront')

@section('title', 'My orders')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-content px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">My orders</h1>
        <p class="mt-lg rounded border border-border bg-white p-lg text-sm text-text-secondary">Your orders will be listed here. You have no orders to show yet.</p>
    </section>
@endsection