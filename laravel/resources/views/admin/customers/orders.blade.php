@extends('layouts.admin')

@section('title', $customer->full_name.' orders')

@section('content')
    @php($tz = config('site.timezone', 'Asia/Dhaka'))

    <p><a href="{{ route('admin.customers.show', $customer->id) }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; {{ $customer->full_name }}</a></p>
    <h1 class="mt-sm text-2xl font-bold text-text-primary">Orders of {{ $customer->full_name }}</h1>
    <p class="mt-xs text-sm text-text-secondary">Every order under this phone number, whether it was placed as a guest or while registered.</p>

    @if ($orders->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No orders yet.</p>
    @else
        <ul class="mt-lg divide-y divide-border rounded border border-border bg-white" aria-label="Orders">
            @foreach ($orders as $order)
                <li data-testid="order-row">
                    @can('order.view')
                        <a href="{{ route('admin.orders.show', $order->order_number) }}" class="block min-h-11 px-lg py-md hover:bg-surface">
                    @else
                        <div class="block min-h-11 px-lg py-md">
                    @endcan
                        <span class="flex flex-wrap items-center justify-between gap-sm">
                            <span class="font-mono text-sm font-semibold text-text-primary">{{ $order->order_number }}</span>
                            <span class="text-sm font-bold text-primary">{{ format_bdt($order->total_amount) }}</span>
                        </span>
                        <span class="mt-sm flex flex-wrap items-center gap-sm">
                            @include('admin.orders._status-badge', ['kind' => 'order', 'value' => $order->order_status->value])
                            @include('admin.orders._status-badge', ['kind' => 'payment', 'value' => $order->payment_status->value])
                            @include('admin.orders._status-badge', ['kind' => 'shipment', 'value' => $order->shipment_state])
                            <span class="text-xs text-text-secondary">{{ $order->created_at->setTimezone($tz)->format('j M Y, g:i a') }}</span>
                        </span>
                    @can('order.view')
                        </a>
                    @else
                        </div>
                    @endcan
                </li>
            @endforeach
        </ul>
        <div class="mt-lg">{{ $orders->links() }}</div>
    @endif
@endsection
