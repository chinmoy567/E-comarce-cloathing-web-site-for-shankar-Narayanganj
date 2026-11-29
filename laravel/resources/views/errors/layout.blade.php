{{-- Shared error page. Never prints exception text; each page passes a fixed, safe message. --}}
@extends('layouts.storefront')

@section('content')
    <section class="mx-auto max-w-narrow px-lg py-3xl text-center">
        <p class="text-sm font-semibold text-primary">Error @yield('code')</p>
        <h1 class="mt-sm text-2xl font-bold text-text-primary">@yield('heading')</h1>
        <p class="mt-md text-text-secondary">@yield('message')</p>
        <a href="{{ url('/') }}" class="mt-2xl inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">
            Go to the home page
        </a>
    </section>
@endsection
