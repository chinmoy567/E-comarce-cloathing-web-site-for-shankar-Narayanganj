@extends('layouts.admin')

@section('title', 'Payments report')

@section('content')
    @php
        $canList = auth('admin')->user()->can('order.view');
        $n = fn ($v) => number_format($v);
    @endphp

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Payments" :meta="$payments['meta']" :range="$range" :export-report="$exportReport" />

    <p class="mt-md text-sm text-text-secondary">Payment figures are counted on their own and are never merged with order or shipment counts.</p>

    <x-admin.reports.metric-row>
        <x-admin.reports.metric-card label="bKash orders" :value="$n($payments['bkashOrders'])" />
        <x-admin.reports.metric-card label="COD orders" :value="$n($payments['codOrders'])" />
        <x-admin.reports.metric-card label="bKash pending verification" :value="$n($payments['bkashPendingVerification'])" />
        <x-admin.reports.metric-card label="bKash verified" :value="$n($payments['bkashVerified'])" />
        <x-admin.reports.metric-card label="bKash rejected" :value="$n($payments['bkashRejected'])" />
        <x-admin.reports.metric-card label="COD pending collection" :value="$n($payments['codPendingCollection'])" />
        <x-admin.reports.metric-card label="COD collected" :value="$n($payments['codCollected'])" />
        <x-admin.reports.metric-card label="COD collection discrepancies" :value="$n($payments['codCollectionDiscrepancies'])"
            hint="Delivered COD orders still marked Pending Collection"
            :attention="$payments['codCollectionDiscrepancies'] > 0"
            :href="$canList ? route('admin.orders.index', ['cod_discrepancy' => 1]) : null" />
    </x-admin.reports.metric-row>
@endsection
