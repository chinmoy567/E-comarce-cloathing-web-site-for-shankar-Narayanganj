@extends('layouts.storefront')

@section('title', 'My orders')

@push('seo')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <section class="mx-auto w-full max-w-content px-lg py-3xl">
        @include('storefront.account._nav')
        <h1 class="text-2xl font-bold text-text-primary">My orders</h1>

        @if ($orders->isEmpty())
            <div class="mt-lg rounded border border-border bg-white p-lg text-sm text-text-secondary">
                <p>You have not placed any orders yet.</p>
                <p class="mt-md"><a href="{{ route('storefront.products') }}" class="inline-flex min-h-11 items-center font-semibold text-primary underline">Shop now</a></p>
            </div>
        @else
            <ul class="mt-lg space-y-md">
                @foreach ($orders as $row)
                    <li class="rounded border border-border bg-white p-lg" data-order-row="{{ $row['orderNumber'] }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-sm">
                            <a href="{{ route('account.orders.show', $row['orderNumber']) }}" class="break-all font-mono text-base font-bold text-primary underline">{{ $row['orderNumber'] }}</a>
                            <span class="text-sm font-semibold text-text-primary">{{ format_bdt($row['totalAmount']) }}</span>
                        </div>
                        <p class="mt-xs text-xs text-text-secondary">{{ $row['placedAt']->timezone('Asia/Dhaka')->format('d M Y') }} &middot; {{ $row['itemCount'] }} {{ \Illuminate\Support\Str::plural('item', $row['itemCount']) }}</p>
                        <x-orders.status-badges class="mt-md" :order-status="$row['orderStatus']" :payment-status="$row['paymentStatus']" :shipment-status="$row['shipmentStatus']" />
                    </li>
                @endforeach
            </ul>
            <div class="mt-lg">{{ $orders->links('partials.pagination') }}</div>
        @endif
    </section>
@endsection
