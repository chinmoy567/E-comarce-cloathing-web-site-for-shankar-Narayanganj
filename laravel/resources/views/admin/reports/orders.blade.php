@extends('layouts.admin')

@section('title', 'Orders report')

@section('content')
    @php
        $canList = auth('admin')->user()->can('order.view');
        $rows = [];
        foreach ($orders['byStatus'] as $status => $count) {
            $rows[] = [
                'status' => status_label($status),
                'count' => $count,
                'label' => status_label($status),
                '_href' => $canList ? route('admin.orders.index', ['order_status' => [$status], 'placed_from' => $range->from, 'placed_to' => $range->to]) : null,
            ];
        }
        $barItems = array_map(fn ($r) => ['label' => $r['label'], 'count' => $r['count'], 'href' => $r['_href']], $rows);
    @endphp

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Orders" :meta="$orders['meta']" :range="$range" :export-report="$exportReport" />

    <x-admin.reports.metric-row>
        <x-admin.reports.metric-card label="Failed shipments" :value="number_format($orders['failedShipments'])" hint="Shipments with a failed creation or delivery" :attention="$orders['failedShipments'] > 0" />
        <x-admin.reports.metric-card label="bKash orders" :value="number_format($orders['byPaymentMethod']['BKASH'])" />
        <x-admin.reports.metric-card label="COD orders" :value="number_format($orders['byPaymentMethod']['COD'])" />
    </x-admin.reports.metric-row>

    <h3 class="mt-2xl text-lg font-semibold text-text-primary">Orders by status</h3>
    <x-admin.reports.bar-list :items="$barItems" label="Orders by status" />
    <x-admin.reports.table
        :columns="[['key' => 'status', 'label' => 'Order status'], ['key' => 'count', 'label' => 'Orders', 'type' => 'int']]"
        :rows="$rows" caption="Orders by status" />
@endsection
