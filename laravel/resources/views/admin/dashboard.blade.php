@extends('layouts.admin')

@section('title', 'Dashboard')

@section('content')
    <h1 class="text-2xl font-bold text-text-primary">Dashboard</h1>
    <p class="mt-sm text-text-secondary">Signed in as {{ $currentStaff['userIdentifier'] }} ({{ ucfirst(strtolower($currentStaff['role'])) }}).</p>

    @if ($summary)
        @php
            $cards = [
                ['label' => 'New orders today', 'value' => $summary['newOrders'], 'href' => route('admin.orders.index'), 'can' => 'order.view'],
                ['label' => 'Awaiting bKash verification', 'value' => $summary['awaitingBkashVerification'], 'href' => route('admin.orders.index', ['tab' => 'pending_verification']), 'can' => 'order.view'],
                ['label' => 'COD awaiting confirmation', 'value' => $summary['codAwaitingConfirmation'], 'href' => route('admin.orders.index', ['tab' => 'cod_pending']), 'can' => 'order.view'],
                ['label' => 'Rejected, awaiting resubmission', 'value' => $summary['rejectedAwaitingResubmission'], 'href' => route('admin.orders.index', ['payment_status' => ['REJECTED']]), 'can' => 'order.view'],
                ['label' => 'Stale unconfirmed', 'value' => $summary['staleUnconfirmed'], 'href' => route('admin.orders.index', ['stale' => 1]), 'can' => 'order.view'],
                ['label' => 'Shipment creation failed', 'value' => $summary['shipmentCreationFailed'], 'href' => route('admin.orders.index', ['shipment_status' => ['CREATION_FAILED']]), 'can' => 'order.view'],
                ['label' => 'COD cash not collected', 'value' => $summary['codCollectionDiscrepancies'], 'href' => route('admin.orders.index', ['cod_discrepancy' => 1]), 'can' => 'order.view'],
            ];
        @endphp
        <ul class="mt-2xl grid gap-md sm:grid-cols-2 lg:grid-cols-4" aria-label="Order counters">
            @foreach ($cards as $card)
                <li>
                    @can($card['can'])
                        <a href="{{ $card['href'] }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                            <span class="text-3xl font-bold text-text-primary" data-testid="counter">{{ $card['value'] }}</span>
                            <span class="text-sm text-text-secondary">{{ $card['label'] }}</span>
                        </a>
                    @else
                        <div class="flex flex-col rounded border border-border bg-white p-lg">
                            <span class="text-3xl font-bold text-text-primary" data-testid="counter">{{ $card['value'] }}</span>
                            <span class="text-sm text-text-secondary">{{ $card['label'] }}</span>
                        </div>
                    @endcan
                </li>
            @endforeach
        </ul>
    @endif

    @if ($recentOrders->isNotEmpty())
        <section class="mt-2xl" aria-labelledby="recent-heading">
            <h2 id="recent-heading" class="text-lg font-semibold text-text-primary">Recent orders</h2>
            <ul class="mt-md divide-y divide-border rounded border border-border bg-white">
                @foreach ($recentOrders as $recent)
                    <li>
                        <a href="{{ route('admin.orders.show', $recent->order_number) }}" class="flex min-h-11 flex-wrap items-center justify-between gap-sm px-lg py-md hover:bg-surface">
                            <span><span class="font-mono text-sm font-semibold text-text-primary">{{ $recent->order_number }}</span> <span class="text-sm text-text-secondary">{{ $recent->full_name }}</span></span>
                            <span class="text-sm text-text-primary">{{ format_bdt($recent->total_amount) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <ul class="mt-2xl grid gap-md md:grid-cols-2">
        @can('order.view')
            <li><a href="{{ route('admin.orders.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Orders</span>
                <span class="text-sm text-text-secondary">Verify payments, confirm and cancel orders.</span>
            </a></li>
        @endcan
        @can('customer.view')
            <li><a href="{{ route('admin.customers.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Customers</span>
                <span class="text-sm text-text-secondary">Registered customers and guest references.</span>
            </a></li>
        @endcan
        @can('user.manager.create')
            <li><a href="{{ route('admin.managers.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Managers</span>
                <span class="text-sm text-text-secondary">Create Manager accounts and choose what they can do.</span>
            </a></li>
        @endcan
        @can('audit.view')
            <li><a href="{{ route('admin.audit-logs.index') }}" class="flex min-h-11 flex-col rounded border border-border bg-white p-lg hover:border-primary">
                <span class="font-semibold text-text-primary">Audit log</span>
                <span class="text-sm text-text-secondary">Who changed what, and when.</span>
            </a></li>
        @endcan
    </ul>
@endsection
