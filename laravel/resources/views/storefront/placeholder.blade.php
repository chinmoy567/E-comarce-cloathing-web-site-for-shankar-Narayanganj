@extends('layouts.storefront')

@push('seo')
    <x-seo description="Frabrilike - clothing and fashion, delivered across Bangladesh." />
@endpush

@section('content')
    <section class="mx-auto max-w-content px-lg py-3xl">
        <h1 class="text-2xl font-bold text-text-primary">Welcome to {{ config('site.name') }}</h1>
        <p class="mt-md text-text-secondary">Our new store is being built. Please check back soon.</p>

        <div class="mt-2xl rounded border border-border bg-surface p-lg" role="status">
            <h2 class="text-sm font-semibold text-text-primary">System status</h2>
            @if ($health['database'] === 'ok')
                <p class="mt-sm text-sm text-accent">All systems are running.</p>
            @else
                <p class="mt-sm text-sm text-error">We are having trouble connecting right now. Please try again in a few minutes.</p>
            @endif
        </div>
    </section>
@endsection
