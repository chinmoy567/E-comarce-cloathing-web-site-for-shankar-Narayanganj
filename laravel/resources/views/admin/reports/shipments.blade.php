@extends('layouts.admin')

@section('title', 'Shipments report')

@section('content')
    @php
        $statusRows = [];
        foreach ($shipments['byStatus'] as $status => $count) {
            $statusRows[] = ['status' => $status, 'label' => status_label($status), 'count' => $count];
        }
    @endphp

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Courier and shipments" :meta="$shipments['meta']" :range="$range" :export-report="$exportReport" />

    <p class="mt-md text-sm text-text-secondary">Success rate is delivered shipments out of those delivered, failed or returned. A courier with none of those shows "Not available".</p>

    <x-admin.reports.table
        :columns="[
            ['key' => 'courierName', 'label' => 'Courier'],
            ['key' => 'total', 'label' => 'Shipments', 'type' => 'int'],
            ['key' => 'delivered', 'label' => 'Delivered', 'type' => 'int'],
            ['key' => 'failedDelivery', 'label' => 'Failed delivery', 'type' => 'int'],
            ['key' => 'returned', 'label' => 'Returned', 'type' => 'int'],
            ['key' => 'creationFailed', 'label' => 'Creation failed', 'type' => 'int'],
            ['key' => 'deliverySuccessRatePercent', 'label' => 'Success rate', 'type' => 'pct'],
        ]"
        :rows="$shipments['byCourier']" caption="Shipments by courier" empty-text="No couriers are set up." />

    <h3 class="mt-2xl text-lg font-semibold text-text-primary">Shipments by status</h3>
    <x-admin.reports.bar-list :items="array_map(fn ($r) => ['label' => $r['label'], 'count' => $r['count']], $statusRows)" label="Shipments by status" />
    <x-admin.reports.table :columns="[['key' => 'label', 'label' => 'Shipment status'], ['key' => 'count', 'label' => 'Shipments', 'type' => 'int']]" :rows="$statusRows" caption="Shipments by status" />
@endsection
