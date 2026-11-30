@extends('layouts.admin')

@section('title', 'Customers report')

@section('content')
    @php($n = fn ($v) => number_format($v))

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Customers" :meta="$customers['meta']" :range="$range" :export-report="$exportReport" />

    <p class="mt-md text-sm text-text-secondary">Counts only. No customer name, phone, email or address appears in reports.</p>

    <x-admin.reports.metric-row>
        <x-admin.reports.metric-card label="Total customers" :value="$n($customers['totalCustomers'])" hint="Registered customers and guest references" />
        <x-admin.reports.metric-card label="Registered customers" :value="$n($customers['registeredCustomers'])" />
        <x-admin.reports.metric-card label="Guest references" :value="$n($customers['guestReferences'])" />
        <x-admin.reports.metric-card label="New customers in range" :value="$n($customers['newCustomersInRange'])" />
        <x-admin.reports.metric-card label="Returning customers" :value="$n($customers['returningCustomers'])" hint="Two or more orders, all time" />
        <x-admin.reports.metric-card label="Average orders per customer" :value="rtrim(rtrim(number_format($customers['averageOrdersPerCustomer'], 2), '0'), '.') ?: '0'" hint="Among customers who ordered in range" />
    </x-admin.reports.metric-row>

    <h3 class="mt-2xl text-lg font-semibold text-text-primary">Orders: registered and guest</h3>
    <x-admin.reports.share-bar label="Orders by registered and guest customers" :segments="[['label' => 'Registered', 'count' => $customers['ordersByRegistered']], ['label' => 'Guest', 'count' => $customers['ordersByGuest']]]" />
@endsection
