@extends('layouts.admin')

@section('title', 'Orders')

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $query = fn (array $extra) => route('admin.orders.index', array_filter($extra, fn ($v) => $v !== null && $v !== '' && $v !== []));
        $active = $filters['tab'];
    @endphp

    <h1 class="text-2xl font-bold text-text-primary">Orders</h1>

    {{-- Status tabs: they scroll sideways on a phone by design. --}}
    <nav aria-label="Order status" class="mt-lg -mx-lg overflow-x-auto px-lg">
        <ul class="flex min-w-max gap-sm border-b border-border">
            @foreach ($tabs as $key => $label)
                <li>
                    <a href="{{ $query(['tab' => $key === 'all' ? null : $key]) }}"
                       @if ($active === $key) aria-current="page" @endif
                       class="inline-flex min-h-11 items-center whitespace-nowrap border-b-2 px-md text-sm font-medium {{ $active === $key ? 'border-primary text-primary' : 'border-transparent text-text-secondary hover:text-text-primary' }}">{{ $label }}</a>
                </li>
            @endforeach
        </ul>
    </nav>

    <form method="GET" action="{{ route('admin.orders.index') }}" class="mt-lg grid gap-md sm:grid-cols-2 lg:grid-cols-4">
        @if ($active !== 'all') <input type="hidden" name="tab" value="{{ $active }}"> @endif
        <div class="sm:col-span-2">
            <label for="q" class="block text-sm font-medium text-text-primary">Search</label>
            <input id="q" name="q" type="search" value="{{ $filters['q'] }}" maxlength="100" placeholder="Order number, name or phone" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="payment_method" class="block text-sm font-medium text-text-primary">Payment method</label>
            <select id="payment_method" name="payment_method" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md">
                <option value="">All</option>
                <option value="BKASH" @selected($filters['payment_method'] === 'BKASH')>bKash</option>
                <option value="COD" @selected($filters['payment_method'] === 'COD')>Cash on delivery</option>
            </select>
        </div>
        <div>
            <label for="guest" class="block text-sm font-medium text-text-primary">Customer</label>
            <select id="guest" name="guest" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md">
                <option value="">Guest and registered</option>
                <option value="1" @selected($filters['guest'] === true)>Guest only</option>
                <option value="0" @selected($filters['guest'] === false)>Registered only</option>
            </select>
        </div>
        <div>
            <label for="placed_from" class="block text-sm font-medium text-text-primary">Placed from</label>
            <input id="placed_from" name="placed_from" type="date" value="{{ $filters['placed_from'] }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md">
        </div>
        <div>
            <label for="placed_to" class="block text-sm font-medium text-text-primary">Placed to</label>
            <input id="placed_to" name="placed_to" type="date" value="{{ $filters['placed_to'] }}" class="mt-xs block min-h-11 w-full rounded border border-border px-md">
        </div>
        <div>
            <label for="sort" class="block text-sm font-medium text-text-primary">Sort by</label>
            <select id="sort" name="sort" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md">
                <option value="placed" @selected($filters['sort'] === 'placed')>Date placed</option>
                <option value="amount" @selected($filters['sort'] === 'amount')>Amount</option>
                <option value="rejected" @selected($filters['sort'] === 'rejected')>Last payment rejection</option>
            </select>
        </div>
        <div>
            <label for="direction" class="block text-sm font-medium text-text-primary">Order</label>
            <select id="direction" name="direction" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md">
                <option value="desc" @selected($filters['direction'] === 'desc')>Newest / highest first</option>
                <option value="asc" @selected($filters['direction'] === 'asc')>Oldest / lowest first</option>
            </select>
        </div>
        <fieldset class="sm:col-span-2 lg:col-span-4">
            <legend class="text-sm font-medium text-text-primary">Needs attention</legend>
            <div class="mt-xs flex flex-wrap gap-x-lg gap-y-xs">
                <label class="inline-flex min-h-11 items-center gap-sm text-sm"><input type="checkbox" name="attention" value="1" @checked($filters['attention'])> Any needing action</label>
                <label class="inline-flex min-h-11 items-center gap-sm text-sm"><input type="checkbox" name="stale" value="1" @checked($filters['stale'])> Stale unconfirmed (over {{ config('frabrilike.orders.stale_hours') }} hours)</label>
                <label class="inline-flex min-h-11 items-center gap-sm text-sm"><input type="checkbox" name="cod_discrepancy" value="1" @checked($filters['cod_discrepancy'])> COD cash not collected</label>
            </div>
        </fieldset>
        <div class="flex items-end gap-md">
            <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Filter</button>
            <a href="{{ route('admin.orders.index') }}" class="inline-flex min-h-11 items-center px-md text-sm text-primary hover:underline">Clear</a>
        </div>
    </form>

    @if ($orders->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No orders match.</p>
    @else
        <ul class="mt-2xl divide-y divide-border rounded border border-border bg-white" aria-label="Orders">
            @foreach ($orders as $order)
                @php
                    $guest = $order->customer_account_type === 'GUEST';
                    $discrepancy = $order->payment_method->value === 'COD' && $order->order_status->value === 'DELIVERED' && $order->payment_status->value === 'PENDING_COLLECTION';
                @endphp
                <li data-testid="order-row">
                    <a href="{{ route('admin.orders.show', $order->order_number) }}" class="block min-h-11 px-lg py-md hover:bg-surface">
                        <span class="flex flex-wrap items-center justify-between gap-sm">
                            <span class="font-mono text-sm font-semibold text-text-primary">{{ $order->order_number }}</span>
                            <span class="text-sm font-bold text-primary">{{ format_bdt($order->total_amount) }}</span>
                        </span>
                        <span class="mt-xs flex flex-wrap items-center gap-sm text-sm text-text-primary">
                            {{ $order->full_name }}
                            <span class="text-text-secondary">{{ $order->phone_number }}</span>
                            @if ($guest) <span class="rounded border border-border px-sm py-xs text-xs font-semibold text-text-secondary" data-badge="guest">Guest</span> @endif
                            <span class="rounded border border-border px-sm py-xs text-xs font-semibold text-text-secondary" data-badge="method">{{ $order->payment_method->value === 'BKASH' ? 'bKash' : 'COD' }}</span>
                            @if ($order->coupon_code) <span class="rounded border border-border px-sm py-xs text-xs text-text-secondary">Coupon {{ $order->coupon_code }}</span> @endif
                            @if ($discrepancy) <span class="rounded border-2 border-error px-sm py-xs text-xs font-semibold text-error" data-badge="discrepancy">Cash not collected</span> @endif
                        </span>
                        <span class="mt-sm flex flex-wrap items-center gap-sm">
                            @include('admin.orders._status-badge', ['kind' => 'order', 'value' => $order->order_status->value])
                            @include('admin.orders._status-badge', ['kind' => 'payment', 'value' => $order->payment_status->value])
                            @include('admin.orders._status-badge', ['kind' => 'shipment', 'value' => $order->shipment_state])
                            <span class="text-xs text-text-secondary">{{ $order->created_at->setTimezone($tz)->format('j M Y, g:i a') }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="mt-lg">{{ $orders->links() }}</div>
    @endif
@endsection
