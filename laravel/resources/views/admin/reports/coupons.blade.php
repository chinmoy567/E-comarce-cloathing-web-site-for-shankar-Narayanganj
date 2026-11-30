@extends('layouts.admin')

@section('title', 'Coupons report')

@section('content')
    @php
        $canView = auth('admin')->user()->can('coupon.view');
        $rows = array_map(fn ($r) => $r + ($canView ? ['_href' => route('admin.coupons.show', $r['couponId'])] : []), $coupons['topCoupons']);
    @endphp

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Coupons and discounts" :meta="$coupons['meta']" :range="$range" :export-report="$exportReport" />

    <x-admin.reports.metric-row>
        <x-admin.reports.metric-card label="Total discount given" :value="format_bdt($coupons['totalDiscountGiven'])" hint="Excludes cancelled and returned orders" />
        <x-admin.reports.metric-card label="Orders with a coupon" :value="number_format($coupons['ordersWithCoupon'])" />
        <x-admin.reports.metric-card label="Orders without a coupon" :value="number_format($coupons['ordersWithoutCoupon'])" />
    </x-admin.reports.metric-row>

    <h3 class="mt-2xl text-lg font-semibold text-text-primary">Most-used coupons</h3>
    <x-admin.reports.table
        :columns="[
            ['key' => 'code', 'label' => 'Coupon'],
            ['key' => 'usageCount', 'label' => 'Used / limit', 'type' => 'usage'],
            ['key' => 'totalDiscount', 'label' => 'Discount given', 'type' => 'money'],
            ['key' => 'distinctCustomers', 'label' => 'Customers', 'type' => 'int'],
        ]"
        :rows="$rows" caption="Most-used coupons" empty-text="No coupons were used in this period." />
@endsection
