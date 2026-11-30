@extends('layouts.admin')

@section('title', 'Sales report')

@section('content')
    @php
        $sortUrl = function (string $sortKey, string $orderKey, array $active, string $col) {
            $dir = $active[0] === $col && $active[1] === 'desc' ? 'asc' : 'desc';

            return route('admin.reports.sales', array_merge(request()->query(), [$sortKey => $col, $orderKey => $dir, 'product_page' => null, 'category_page' => null]));
        };
        $dirOf = fn (array $active, string $col) => $active[0] === $col ? $active[1] : null;
        $money = fn ($v) => format_bdt($v);
        $productCols = [
            ['key' => 'productName', 'label' => 'Product'],
            ['key' => 'unitsSold', 'label' => 'Units sold', 'type' => 'int', 'sort' => $sortUrl('psort', 'porder', $productSort, 'unitsSold'), 'dir' => $dirOf($productSort, 'unitsSold')],
            ['key' => 'revenue', 'label' => 'Revenue', 'type' => 'money', 'sort' => $sortUrl('psort', 'porder', $productSort, 'revenue'), 'dir' => $dirOf($productSort, 'revenue')],
            ['key' => 'orderCount', 'label' => 'Orders', 'type' => 'int', 'sort' => $sortUrl('psort', 'porder', $productSort, 'orderCount'), 'dir' => $dirOf($productSort, 'orderCount')],
        ];
        $categoryCols = [
            ['key' => 'categoryName', 'label' => 'Category'],
            ['key' => 'unitsSold', 'label' => 'Units sold', 'type' => 'int', 'sort' => $sortUrl('csort', 'corder', $categorySort, 'unitsSold'), 'dir' => $dirOf($categorySort, 'unitsSold')],
            ['key' => 'revenue', 'label' => 'Revenue', 'type' => 'money', 'sort' => $sortUrl('csort', 'corder', $categorySort, 'revenue'), 'dir' => $dirOf($categorySort, 'revenue')],
        ];
        $canEditProducts = auth('admin')->user()->can('product.update');
        $productRows = array_map(fn ($r) => $r + ($canEditProducts ? ['_href' => route('admin.catalogue.products.show', $r['productId'])] : []), $products['data']);
        $trendCols = [
            ['key' => 'day', 'label' => $granularity === 'day' ? 'Day' : ($granularity === 'week' ? 'Week from' : 'Month')],
            ['key' => 'ordersPlaced', 'label' => 'Placed', 'type' => 'int'],
            ['key' => 'ordersConfirmed', 'label' => 'Confirmed', 'type' => 'int'],
            ['key' => 'ordersDelivered', 'label' => 'Delivered', 'type' => 'int'],
            ['key' => 'ordersCancelled', 'label' => 'Cancelled', 'type' => 'int'],
            ['key' => 'ordersReturned', 'label' => 'Returned', 'type' => 'int'],
            ['key' => 'grossSubtotal', 'label' => 'Gross subtotal', 'type' => 'money'],
            ['key' => 'totalDiscount', 'label' => 'Discount', 'type' => 'money'],
            ['key' => 'totalShipping', 'label' => 'Shipping', 'type' => 'money'],
            ['key' => 'netRevenue', 'label' => 'Delivered revenue', 'type' => 'money'],
            ['key' => 'bkashOrders', 'label' => 'bKash', 'type' => 'int'],
            ['key' => 'codOrders', 'label' => 'COD', 'type' => 'int'],
            ['key' => 'couponOrders', 'label' => 'With coupon', 'type' => 'int'],
        ];
        $isMoney = in_array($measure, ['netRevenue', 'totalDiscount'], true);
    @endphp

    @include('admin.reports.partials.tabs')

    <x-admin.reports.header title="Sales" :meta="$summary['meta']" :range="$range" :export-report="$exportReport" :rollup="false" />

    <p class="mt-md rounded border border-border bg-white p-lg text-sm text-text-secondary" data-testid="revenue-rule">
        Revenue is counted when an order is <strong>Delivered</strong>. Orders still on their way are pipeline value, and cancelled orders are left out of revenue.
    </p>

    <x-admin.reports.metric-row>
        <x-admin.reports.metric-card label="Delivered revenue" :value="$money($summary['deliveredRevenue'])" hint="Recognized when an order is Delivered" data-figure="deliveredRevenue" />
        <x-admin.reports.metric-card label="Pipeline value" :value="$money($summary['pipelineValue'])" hint="Placed, not yet delivered or cancelled" data-figure="pipelineValue" />
        <x-admin.reports.metric-card label="Cancelled value" :value="$money($summary['cancelledValue'])" hint="Excluded from revenue" data-figure="cancelledValue" />
        <x-admin.reports.metric-card label="Orders delivered" :value="number_format($summary['ordersDelivered'])" />
        <x-admin.reports.metric-card label="Average order value" :value="$money($summary['averageOrderValue'])" hint="Delivered revenue per delivered order" />
        <x-admin.reports.metric-card label="Discount given" :value="$money($summary['totalDiscountGiven'])" hint="Excludes cancelled and returned orders" />
        <x-admin.reports.metric-card label="Shipping charged" :value="$money($summary['totalShipping'])" hint="Excludes cancelled and returned orders" />
    </x-admin.reports.metric-row>

    <section aria-labelledby="trend-title" class="mt-3xl">
        <x-admin.reports.header title="Sales trend" :meta="$trend['meta']" :range="$range" :export-report="\App\Enums\ReportName::SALES_TREND" :rollup="true" />
        <h3 id="trend-title" class="sr-only">Sales trend</h3>

        <nav aria-label="Trend measure" class="mt-md flex flex-wrap gap-sm">
            @foreach ($measures as $key => $label)
                <a href="{{ route('admin.reports.sales', array_merge(request()->query(), ['measure' => $key])) }}" @if ($measure === $key) aria-current="true" @endif
                   class="inline-flex min-h-11 items-center rounded border px-lg text-sm {{ $measure === $key ? 'border-secondary bg-secondary font-semibold text-white' : 'border-border bg-white text-text-primary hover:bg-surface' }}">{{ $label }}</a>
            @endforeach
        </nav>

        @if (count($trend['points']) === 0)
            <p class="mt-lg rounded border border-border bg-white p-lg text-text-secondary" data-testid="report-empty">No trend data for this period yet. The trend refreshes hourly.</p>
        @else
            <x-admin.reports.trend-chart :points="$trend['points']" :measure="$measure" :label="$measures[$measure]" :money="$isMoney" :granularity="$granularity" />
            <x-admin.reports.table :columns="$trendCols" :rows="$trend['points']" :caption="'Sales trend by '.$granularity" />
        @endif
    </section>

    <section aria-labelledby="by-product" class="mt-3xl">
        <x-admin.reports.header title="Sales by product" :meta="$products['meta']" :range="$range" :export-report="\App\Enums\ReportName::SALES_BY_PRODUCT" />
        <x-admin.reports.table :columns="$productCols" :rows="$productRows" caption="Sales by product (delivered orders)" empty-text="No delivered orders in this period." />
        <x-admin.reports.pagination :paginator="$productPager" />
    </section>

    <section aria-labelledby="by-category" class="mt-3xl">
        <x-admin.reports.header title="Sales by category" :meta="$categories['meta']" :range="$range" :export-report="\App\Enums\ReportName::SALES_BY_CATEGORY" />
        <x-admin.reports.table :columns="$categoryCols" :rows="$categories['data']" caption="Sales by category (delivered orders)" empty-text="No delivered orders in this period." />
        <x-admin.reports.pagination :paginator="$categoryPager" />
    </section>
@endsection
